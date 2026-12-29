<?php

namespace App\Services;

use App\Models\JoiningContract;
use App\Models\Mediator;
use App\Models\OperatorDetails;
use App\Models\User;
use App\Models\UserRole;
use App\Support\BilingualText;
use App\Support\DocumentFiles;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Договор присоединения: медиатор подписывает его ЭЦП после одобрения заявки и только тогда
 * получает роль. Действующие медиаторы подписывают его в кабинете. Включение — config/joining_contract.php.
 */
class JoiningContracts
{
    // Один PDF: казахский и русский тексты в две колонки, медиатор подписывает оба сразу
    const VIEW = 'joining_contract.document';
    const PARTS = ['joining_contract.document', 'joining_contract.text_ru', 'joining_contract.text_kk'];

    private $applications;
    private $sigex;

    public function __construct(MediatorApplications $applications, SigexDocuments $sigex)
    {
        $this->applications = $applications;
        $this->sigex = $sigex;
    }

    // Без данных ИП договор не с кем заключать — считаем выключенным
    public static function enabled(): bool
    {
        return (bool) config('joining_contract.enabled') && self::operator() !== null;
    }

    private static function operator(): ?array
    {
        return optional(OperatorDetails::current())->forContract();
    }

    // ИИН самого оператора (ИП): ему договор с собой подписывать не нужно
    public static function operatorIin(): ?string
    {
        return optional(OperatorDetails::current())->iin ?: null;
    }

    /** Для кабинета; null — человеку договор не нужен и подписанного нет */
    public function forProfile(User $user): ?array
    {
        $signed = $this->latestSigned([$user->user_id])->get($user->user_id);
        $required = $this->isRequired($user);

        return $signed || $required ? ['required' => $required, 'signed' => $this->format($signed)] : null;
    }

    /**
     * Последние подписанные договоры: user_id => строка.
     *
     * @param iterable<int> $userIds
     */
    public function latestSigned($userIds)
    {
        return JoiningContract::whereIn('user_id', $userIds)->whereNotNull('signed_at')
            ->orderBy('id')->get()->keyBy('user_id');
    }

    public function format(?JoiningContract $contract): ?array
    {
        return $contract ? [
            'uuid' => $contract->uuid,
            'version' => $contract->version,
            'signed_at' => $contract->signed_at,
            'terminated_at' => $contract->terminated_at,
        ] : null;
    }

    // Ждёт подписи: одобренная заявка или действующий медиатор без договора текущей редакции
    public function isRequired(User $user): bool
    {
        if ($this->applications->awaitingContract($user->user_id)) {
            return true;
        }

        return self::enabled() && $this->unsignedMediators()->where('user_id', $user->user_id)->exists();
    }

    /**
     * Действующие медиаторы без договора текущей редакции. Самому оператору (ИП) подписывать
     * договор с собой не нужно.
     */
    public function unsignedMediators()
    {
        return User::whereIn('user_id', UserRole::where('role_type_id', MediatorApplications::ROLE_MEDIATOR)->select('user_id'))
            ->whereNotIn('user_id', JoiningContract::where('version', config('joining_contract.version'))
                ->whereNotNull('signed_at')->whereNull('terminated_at')->select('user_id'))
            ->where('iin', '<>', self::operator()['iin'] ?? '');
    }

    /**
     * Договор на подпись. Прежний черновик используется, пока не изменились данные и текст:
     * человек мог уже открыть его в приложении eGov.
     *
     * @return JoiningContract|string договор или ключ перевода ошибки
     */
    public function prepare(User $user)
    {
        return DB::transaction(function () use ($user) {
            // Двойное нажатие не создаёт два черновика
            DB::table('users')->where('user_id', $user->user_id)->lockForUpdate()->first();

            if (!$this->isRequired($user)) {
                return 'mediator.contract_not_needed';
            }

            $draft = JoiningContract::where('user_id', $user->user_id)->whereNull('signed_at')->first();

            if ($draft && $this->isCurrent($draft, $user)) {
                return $draft;
            }

            if ($draft) {
                $draft->delete();
                DocumentFiles::deleteAll(DocumentFiles::JOINING, $draft->uuid);
            }

            $contract = new JoiningContract();
            $contract->uuid = (string) Str::uuid();
            $contract->user_id = $user->user_id;
            $contract->version = config('joining_contract.version');
            $contract->data = Crypt::encryptString(json_encode($this->data($user)));
            $contract->save();

            DocumentFiles::put(DocumentFiles::JOINING, 'original', $contract->uuid, $this->pdf($contract));

            return $contract;
        });
    }

    public function find(?string $uuid): ?JoiningContract
    {
        return $uuid ? JoiningContract::where('uuid', $uuid)->first() : null;
    }

    // Черновик, который этот человек может подписать (QR: до подписи в приложении)
    public function isSigner(?User $user, JoiningContract $contract): bool
    {
        return $user && (int) $contract->user_id === (int) $user->user_id && !$contract->signed_at;
    }

    // Подписанный договор или, пока его не подписали, черновик
    public function file(JoiningContract $contract): ?string
    {
        return DocumentFiles::get(DocumentFiles::JOINING, $contract->signed_at ? 'signed' : 'original', $contract->uuid);
    }

    /** Файл .cms для независимой проверки подписи; null — договор ещё не подписан */
    public function cms(JoiningContract $contract): ?string
    {
        $original = DocumentFiles::get(DocumentFiles::JOINING, 'original', $contract->uuid);

        return $contract->signed_at && $original !== null
            ? $this->sigex->cms($contract->sigex_document_id, $original)
            : null;
    }

    /**
     * Сохранить подпись; новому медиатору — выдать роль. Кто подписал, проверяет SIGEX по ИИН
     * (подпись из приложения eGov приходит без входа на сайт).
     *
     * @return string|null ключ перевода ошибки или null
     * @throws \App\Exceptions\SigexException
     */
    public function sign(string $uuid, string $signature): ?string
    {
        return DB::transaction(function () use ($uuid, $signature) {
            $contract = JoiningContract::where('uuid', $uuid)->lockForUpdate()->first();

            if (!$contract) {
                return 'mediator.contract_changed';
            }

            // Подпись уже сохранена (например, по QR, а страница прислала её ещё раз)
            if ($contract->signed_at) {
                return null;
            }

            $user = User::findOrFail($contract->user_id);

            if (!$this->isRequired($user)) {
                return 'mediator.contract_not_needed';
            }

            // Данные или текст изменились, пока договор был открыт: подписывать нужно новый
            $pdf = DocumentFiles::get(DocumentFiles::JOINING, 'original', $uuid);

            if ($pdf === null || !$this->isCurrent($contract, $user)) {
                return 'mediator.contract_changed';
            }

            $contract->sigex_document_id = $this->sigex->create("$uuid.pdf", $signature, [$user->iin], $pdf);
            $sign = $this->sigex->signatures($contract->sigex_document_id)[0];

            $contract->sigex_sign_id = $sign['signId'];
            $contract->sigex_sign = Crypt::encryptString(json_encode($sign));
            $contract->signed_at = Carbon::createFromTimestamp($sign['storedAt'] / 1000, config('app.timezone'));
            $contract->save();

            DocumentFiles::put(DocumentFiles::JOINING, 'signed', $uuid, $this->pdf($contract, $sign));

            $this->applications->completeAfterContract($user->user_id);
            app(UserNotifier::class)->markJoiningContractRead($user->user_id);

            return null;
        });
    }

    /* ---------- Внутреннее ---------- */

    private function isCurrent(JoiningContract $contract, User $user): bool
    {
        return $contract->version === config('joining_contract.version')
            && json_decode(Crypt::decryptString($contract->data), true) === $this->data($user);
    }

    // Всё, от чего зависит PDF: у нового медиатора сведения — из одобренной анкеты
    private function data(User $user): array
    {
        $form = $this->applications->awaitingContract($user->user_id);
        $profile = $user->data ? json_decode(Crypt::decryptString($user->data), true) : [];
        $mediator = $form ?? optional(Mediator::where('user_id', $user->user_id)->orderBy('id')->first())->getAttributes();
        $source = $form ?? $profile;

        return [
            'full_name' => trim(preg_replace('/\s+/u', ' ', "$user->last_name $user->first_name $user->given_name")),
            'iin' => $user->iin,
            'association' => $mediator['association_name_full'] ?? null,
            'cert_num' => $mediator['cert_num'] ?? null,
            'cert_date' => substr((string) ($mediator['cert_date'] ?? ''), 0, 10),
            'phone' => $source['phone'] ?? null,
            'email' => $source['email'] ?? null,
            'operator' => self::operator(),
            // Изменился любой из текстов — черновик собирается заново
            'text' => sha1(implode('', array_map(fn ($view) => sha1_file(view()->getFinder()->find($view)), self::PARTS))),
        ];
    }

    private function pdf(JoiningContract $contract, ?array $sign = null): string
    {
        $vars = [
            'contract' => $contract,
            'data' => json_decode(Crypt::decryptString($contract->data)),
            'sign' => $sign ? (object) $sign : null,
        ];

        // Казахский слева, русский справа: абзац напротив абзаца
        $rows = BilingualText::rows(view('joining_contract.text_kk', $vars)->render(), view('joining_contract.text_ru', $vars)->render());

        $pdf = Pdf::loadView(self::VIEW, $vars + ['rows' => $rows])
            ->setOption('title', $contract->uuid . '.pdf')
            ->setOption('author', 'EMediator.kz');

        $pdf->render();

        $pdf->getDomPDF()->getCanvas()->page_script(function ($page, $count, $canvas, $fonts) {
            $text = "$page / $count";
            $font = $fonts->getFont('Roboto', 'normal');
            $x = $canvas->get_width() - $fonts->getTextWidth($text, $font, 10) - 40;
            $canvas->text($x, $canvas->get_height() - 34, $text, $font, 10, [0.5, 0.5, 0.5]);
        });

        return $pdf->output();
    }
}
