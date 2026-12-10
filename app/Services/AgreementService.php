<?php
namespace App\Services;
use App\Models\Agreement;
use App\Models\AgreementType;
use App\Models\User;
use App\Models\Mediator;
use App\Models\AgreementParty;
use App\Models\AgreementTypicalPoint;
use App\Models\MediationContract;
use App\Models\MediationContractParty;
use App\Models\MediationContractTypicalPoint;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Barryvdh\DomPDF\Facade\Pdf;
use Storage;
use Carbon\Carbon;

class AgreementService
{
    /**
     * Превью шапки документа по данным формы (до сохранения).
     * $doctype: 'agreement' — соглашение, 'contract' — договор медиации:
     * в договор входят только стороны с отметкой data.contract.includes.
     */
    public function create_agreement_preview($parties, $mediator_id, $lang = 'ru', $doctype = 'agreement'){
        $lang = $this->document_lang($lang);

        if ($doctype === 'contract') {
            $parties = array_values(array_filter($parties, function ($party) {
                return ($party['data']['contract']['includes'] ?? false) === true;
            }));

            // Без сторон договора шапка бессмысленна
            if (!count($parties)) {
                return null;
            }
        }

        foreach ($parties as &$party) {
            $party['is_mediator'] = 0;
        }

        unset($party); // важно!

        $mediator = User::select(
            'iin',
            'first_name',
            'last_name',
            'given_name',
            'data',
            'user_id'
        )
        ->where('user_id', $mediator_id)
        ->firstOrFail();

        $mediator_data = Mediator::where('user_id', $mediator->user_id)
        ->first();

        $mediatorObj = (object) [
            'iin' => $mediator->iin,
            'first_name' => $mediator->first_name,
            'last_name' => $mediator->last_name,
            'given_name' => $mediator->given_name,
            'data' => isset($mediator->data) ? json_decode(Crypt::decryptString($mediator->data)) : null,
            'user_id' => $mediator->user_id,
            'mediator' => $mediator_data,
            'is_mediator' => 1,
        ];

        $parties[] = $mediatorObj;

        return view('layouts.parts.header', [
            'doctype' => $doctype,
            'document' => (object) [
                'updated_at' => now()
            ],
            // 'data' => json_decode(json_encode($agreement_data)),
            'parties' => json_decode(json_encode($parties)),
            // 'signed' => true
            'lang' => $lang,
            'lang_id' => self::DOCUMENT_LANG_IDS[$lang],
        ])->render();
    }

    public function create_agreement_file($uuid, $lang_id, $signed){
        // Язык соглашения хранится в самом соглашении и не зависит от языка интерфейса
        // того, кто сохраняет или подписывает ($lang_id оставлен для совместимости вызовов)
        $agreement_lang = $this->document_lang(Agreement::where('uuid', $uuid)->value('lang'));
        $lang_id = self::DOCUMENT_LANG_IDS[$agreement_lang];

        $agreement = Agreement::leftJoin('types_of_agreements', 'agreements.agreement_type_id', '=', 'types_of_agreements.agreement_type_id')
        ->leftJoin('types_of_agreements_lang', 'types_of_agreements.agreement_type_id', '=', 'types_of_agreements_lang.agreement_type_id')
        ->leftJoin('users as initiator', 'agreements.initiator_id', '=', 'initiator.user_id')
        ->select(
            'agreements.agreement_id',
            'agreements.uuid',
            'agreements.data',
            'agreements.sigex_document_id',
            'initiator.first_name as initiator_first_name',
            'initiator.last_name as initiator_last_name',
            'types_of_agreements.agreement_slug',
            'types_of_agreements_lang.agreement_type_name',
            'agreements.status_type_id',
            'agreements.created_at',
            'agreements.updated_at'
        )
        ->where('agreements.uuid', $uuid)
        ->where('types_of_agreements_lang.lang_id', '=', $lang_id)
        ->distinct()
        ->firstOrFail();

        $agreement_parties = AgreementParty::leftJoin('users', 'agreement_parties.user_id', '=', 'users.user_id')
        ->select(
            'users.first_name',
            'users.last_name',
            'users.given_name',
            'users.iin',
            'users.data',
            'agreement_parties.user_id',
            'agreement_parties.is_mediator',
            'agreement_parties.sigex_sign_id',
            'agreement_parties.sigex_sign',
            'agreement_parties.signed_at',
            'agreement_parties.attorney_data',
            'agreement_parties.party_snapshot'
        )
        ->where('agreement_parties.agreement_id', $agreement->agreement_id)
        ->orderBy('agreement_parties.id', 'asc')
        ->get();

        foreach ($agreement_parties as $key => $party) {
            // Данные стороны — сохранённые вместе с соглашением, а не текущий профиль
            $this->apply_contract_party_snapshot($party);

            if(isset($party->data)){
                $party->data = json_decode(Crypt::decryptString($party->data));
            }

            if(isset($party->attorney_data)){
                $party->data->attorney = json_decode(Crypt::decryptString($party->attorney_data));
            }

            if(isset($party->sigex_sign)){
                $sign = json_decode(Crypt::decryptString($party->sigex_sign));

                $party->qr_text = generateSignedQr($sign, $agreement->uuid);
            }

            if($party->is_mediator === 1){
                $mediator = Mediator::where('user_id', $party->user_id)
                ->first();

                $party->mediator = $mediator;
            }
        }

        $typical_points = $this->get_agreement_typical_points($lang_id);

        $custom_agreement_types = ['arbitary', 'custom'];

        $agreement_slug = in_array($agreement->agreement_slug, $custom_agreement_types) ? 'arbitary_custom' : $agreement->agreement_slug;

        // Шаблон на языке соглашения: agreements/kk/<slug>, если он есть, иначе русский
        $view = 'agreements.'.$agreement_slug;

        if ($agreement_lang !== 'ru' && View::exists('agreements.'.$agreement_lang.'.'.$agreement_slug)) {
            $view = 'agreements.'.$agreement_lang.'.'.$agreement_slug;
        }

        $pdf = Pdf::loadView($view, [
            'doctype' => 'agreement',
            'document' => $agreement,
            'data' => json_decode(Crypt::decryptString($agreement->data)),
            'parties' => $agreement_parties,
            'points' => $typical_points,
            'signed' => $signed,
            'lang' => $agreement_lang,
            'lang_id' => $lang_id,
        ])
        ->setOption('title', $uuid.'.pdf')
        ->setOption('author', 'EMediator.kz');

        // $dompdf = $pdf->getDomPDF();
        // $dompdf->render(); // <-- обязательно!
        // $canvas = $dompdf->getCanvas();

        // $width  = $canvas->get_width();
        // $height = $canvas->get_height();

        // $dompdf = $pdf->getDomPDF();
        // $canvas = $dompdf->getCanvas();

        // $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) {

        //     $text = "ЧЕРНОВИК";
        //     $font = $fontMetrics->getFont("Roboto", "Bold");
        //     $size = 70;

        //     // размеры страницы
        //     $width  = $canvas->get_width();
        //     $height = $canvas->get_height();

        //     // центр страницы
        //     $centerX = $width / 2;
        //     $centerY = $height / 2;
        //     $y = $centerY - ($size / 3);

        //     // ширина текста
        //     $textWidth = $fontMetrics->getTextWidth($text, $font, $size);

        //     $canvas->set_opacity(0.2);

        //     // поворачиваем ВОКРУГ центра страницы
        //     $canvas->rotate(45, $centerX, $centerY);

        //     $canvas->text(
        //         $centerX - ($textWidth / 2),
        //         $y,
        //         $text,
        //         $font,
        //         $size,
        //         [1, 0, 0] //красный
        //     );

        //     // вернуть обратно систему координат
        //     $canvas->rotate(0, 0, 0);

        //         // вернуть стандартную непрозрачность
        //     $canvas->set_opacity(1);
        // });

        // $filename = sprintf(
        //     'agreement_%s_%s.pdf',
        //     $agreement->uuid,
        //     $agreement->created_at->format('d-m-Y')
        // );

        // 1. Сначала подготавливаем PDF и принудительно рендерим, чтобы зафиксировать структуру
        $dompdf = $pdf->getDomPDF();
        $dompdf->render(); 
        $canvas = $dompdf->getCanvas();

        // 2. Используем рабочую для вашей системы функцию page_script
        $page_label = $this->page_label($agreement_lang);
        $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($page_label) {
            
            // Формируем текст нумерации
            $text = $page_label . " " . $pageNumber . "/" . $pageCount;
            
            // Используем Helvetica, так как она вшита в ядро Dompdf по умолчанию
            $font = $fontMetrics->getFont("Roboto", "normal");
            $size = 12;

            // Размеры страницы для расчета координат
            $width  = $canvas->get_width();
            $height = $canvas->get_height();

            // Считаем ширину текста, чтобы выровнять его ровно по центру
            $textWidth = $fontMetrics->getTextWidth($text, $font, $size);
            
            // Координаты: центр по горизонтали, и 40 пикселей от низа страницы
            $x = $width - $textWidth - 40;
            $y = $height - 40; 

            // Отрисовываем текст (цвет черный - [0, 0, 0])
            $canvas->text($x, $y, $text, $font, $size, [0.5, 0.5, 0.5]);
        });

        $path = $signed === true ? 'signed' : 'original';

        // путь относительно storage/app/public
        $path = 'agreements/'.$path.'/'.$uuid.'.pdf';

        // сохраняем файл
        Storage::disk('public')->put($path, $pdf->output());
    }

    public function create_mediation_contract_file($agreement_id, $lang_id, $signed){

        $mediation_contract = MediationContract::where('agreement_id', '=', $agreement_id)
        ->firstOrFail();

        $contract_parties = MediationContractParty::leftJoin('users', 'mediation_contract_parties.user_id', '=', 'users.user_id')
        ->select(
            'users.first_name',
            'users.last_name',
            'users.given_name',
            'users.iin',
            'users.data',
            'mediation_contract_parties.user_id',
            'mediation_contract_parties.is_mediator',
            'mediation_contract_parties.sigex_sign_id',
            'mediation_contract_parties.sigex_sign',
            'mediation_contract_parties.signed_at',
            'mediation_contract_parties.attorney_data',
            'mediation_contract_parties.party_snapshot'
        )
        ->where('mediation_contract_parties.mediation_contract_id', $mediation_contract->mediation_contract_id)
        ->orderBy('mediation_contract_parties.id', 'asc')
        ->get();

        foreach ($contract_parties as $key => $party) {
            // Данные стороны — на момент создания договора, а не текущие из профиля
            $this->apply_contract_party_snapshot($party);

            if(isset($party->data)){
                $party->data = json_decode(Crypt::decryptString($party->data));
            }

            if(isset($party->attorney_data)){
                $party->data->attorney = json_decode(Crypt::decryptString($party->attorney_data));
            }

            if(isset($party->sigex_sign)){
                $sign = json_decode(Crypt::decryptString($party->sigex_sign));

                $party->qr_text = generateSignedQr($sign, $mediation_contract->uuid);
            }

            if($party->is_mediator === 1){
                $party->mediator = $this->contract_party_mediator($party);
            }
        }
        
        $contract_data = json_decode(Crypt::decryptString($mediation_contract->data));

        // Язык договора хранится в самом договоре и не зависит от языка интерфейса того,
        // кто сохраняет или подписывает. Договоры, созданные до этого, — русские.
        $contract_lang = $this->contract_lang($contract_data);
        $contract_lang_id = self::DOCUMENT_LANG_IDS[$contract_lang];

        // Пункты договора: сохранённые пользователем, а для договоров,
        // созданных до появления редактора, — типовые
        $contract_points = !empty($contract_data->points)
            ? json_decode(json_encode($contract_data->points))
            : json_decode(json_encode($this->get_contract_typical_points($contract_lang_id)));

        $contract_points = $this->fill_contract_placeholders($contract_points, $contract_data, $contract_lang);

        $pdf = Pdf::loadView('layouts.mediation.contract', [
            'doctype' => 'contract',
            'document' => $mediation_contract,
            'data' => $contract_data,
            'points' => $contract_points,
            'parties' => $contract_parties,
            'signed' => $signed,
            'lang' => $contract_lang,
            'lang_id' => $contract_lang_id,
        ])
        ->setOption('title', $mediation_contract->uuid.'.pdf')
        ->setOption('author', 'EMediator.kz');

        // $dompdf = $pdf->getDomPDF();
        // $dompdf->render(); // <-- обязательно!
        // $canvas = $dompdf->getCanvas();

        // $width  = $canvas->get_width();
        // $height = $canvas->get_height();

        // $dompdf = $pdf->getDomPDF();
        // $canvas = $dompdf->getCanvas();

        // $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) {

        //     $text = "ЧЕРНОВИК";
        //     $font = $fontMetrics->getFont("Roboto", "Bold");
        //     $size = 70;

        //     // размеры страницы
        //     $width  = $canvas->get_width();
        //     $height = $canvas->get_height();

        //     // центр страницы
        //     $centerX = $width / 2;
        //     $centerY = $height / 2;
        //     $y = $centerY - ($size / 3);

        //     // ширина текста
        //     $textWidth = $fontMetrics->getTextWidth($text, $font, $size);

        //     $canvas->set_opacity(0.2);

        //     // поворачиваем ВОКРУГ центра страницы
        //     $canvas->rotate(45, $centerX, $centerY);

        //     $canvas->text(
        //         $centerX - ($textWidth / 2),
        //         $y,
        //         $text,
        //         $font,
        //         $size,
        //         [1, 0, 0] //красный
        //     );

        //     // вернуть обратно систему координат
        //     $canvas->rotate(0, 0, 0);

        //         // вернуть стандартную непрозрачность
        //     $canvas->set_opacity(1);
        // });

        // $filename = sprintf(
        //     'agreement_%s_%s.pdf',
        //     $agreement->uuid,
        //     $agreement->created_at->format('d-m-Y')
        // );

        // 1. Сначала подготавливаем PDF и принудительно рендерим, чтобы зафиксировать структуру
        $dompdf = $pdf->getDomPDF();
        $dompdf->render(); 
        $canvas = $dompdf->getCanvas();

        // 2. Используем рабочую для вашей системы функцию page_script
        $page_label = $this->page_label($contract_lang);
        $canvas->page_script(function ($pageNumber, $pageCount, $canvas, $fontMetrics) use ($page_label) {
            
            // Формируем текст нумерации
            $text = $page_label . " " . $pageNumber . "/" . $pageCount;
            
            // Используем Helvetica, так как она вшита в ядро Dompdf по умолчанию
            $font = $fontMetrics->getFont("Roboto", "normal");
            $size = 12;

            // Размеры страницы для расчета координат
            $width  = $canvas->get_width();
            $height = $canvas->get_height();

            // Считаем ширину текста, чтобы выровнять его ровно по центру
            $textWidth = $fontMetrics->getTextWidth($text, $font, $size);
            
            // Координаты: центр по горизонтали, и 40 пикселей от низа страницы
            $x = $width - $textWidth - 40;
            $y = $height - 40; 

            // Отрисовываем текст (цвет черный - [0, 0, 0])
            $canvas->text($x, $y, $text, $font, $size, [0.5, 0.5, 0.5]);
        });

        $path = $signed === true ? 'signed' : 'original';

        // путь относительно storage/app/public
        $path = 'agreements/contracts/'.$path.'/'.$mediation_contract->uuid.'.pdf';

        // сохраняем файл
        Storage::disk('public')->put($path, $pdf->output());
    }

    /**
     * Снимок данных стороны договора на текущий момент (зашифрованный JSON).
     * data хранится в том же зашифрованном виде, что и users.data,
     * поэтому код, читающий стороны, после apply_contract_party_snapshot() не меняется.
     */
    public function make_contract_party_snapshot($user_id, $is_mediator)
    {
        $user = User::where('user_id', $user_id)->first();

        if (!$user) {
            return null;
        }

        $snapshot = [
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'given_name' => $user->given_name,
            'iin' => $user->iin,
            'data' => $user->getRawOriginal('data'),
            'mediator' => $is_mediator
                ? optional(Mediator::where('user_id', $user_id)->first())->toArray()
                : null,
        ];

        return Crypt::encryptString(json_encode($snapshot));
    }

    /**
     * Снимок стороны по данным, введённым в форму соглашения (а не из профиля):
     * профиль чужого человека форма больше не перезаписывает, а документ должен
     * показывать то, что ввели для него. Формат — тот же, что у make_contract_party_snapshot.
     */
    public function make_party_snapshot_from_input(array $person)
    {
        $name = function ($value) {
            return isset($value) && $value !== '' ? mb_ucwords($value) : null;
        };

        return Crypt::encryptString(json_encode([
            'first_name' => $name($person['first_name'] ?? null),
            'last_name' => $name($person['last_name'] ?? null),
            'given_name' => $name($person['given_name'] ?? null),
            'iin' => $person['iin'] ?? null,
            'data' => Crypt::encryptString(json_encode($person['data'] ?? null)),
            'mediator' => null,
        ]));
    }

    /**
     * Подменяет данные стороны (договора или соглашения; из users / mediators) снимком на момент сохранения документа.
     * Вызывать сразу после выборки, до расшифровки $party->data.
     * Для договоров без снимка ничего не меняет.
     */
    public function apply_contract_party_snapshot($party)
    {
        $raw = $party->party_snapshot ?? null;
        unset($party->party_snapshot);

        if (empty($raw)) {
            return $party;
        }

        $snapshot = json_decode(Crypt::decryptString($raw));

        if (!$snapshot) {
            return $party;
        }

        $party->first_name = $snapshot->first_name;
        $party->last_name = $snapshot->last_name;
        $party->given_name = $snapshot->given_name;
        $party->iin = $snapshot->iin;
        $party->data = $snapshot->data;

        if (!empty($snapshot->mediator)) {
            $party->snapshot_mediator = $snapshot->mediator;
        }

        return $party;
    }

    /**
     * Сведения о медиаторе стороны договора: из снимка, если он есть, иначе — текущие.
     */
    public function contract_party_mediator($party)
    {
        if (isset($party->snapshot_mediator)) {
            $mediator = $party->snapshot_mediator;
            unset($party->snapshot_mediator);

            return $mediator;
        }

        return Mediator::where('user_id', $party->user_id)->first();
    }

    /**
     * Типовые пункты договора медиации деревом: [{point_id, content, children: [...]}].
     * Если для языка пунктов нет — берём русские.
     */
    public function get_contract_typical_points($lang_id)
    {
        $query = MediationContractTypicalPoint::where('show_status_id', 1)
        ->orderBy('sort_num', 'asc')
        ->orderBy('point_id', 'asc');

        $points = (clone $query)->where('lang_id', $lang_id)->get();

        if ($points->isEmpty()) {
            $points = (clone $query)->where('lang_id', 2)->get();
        }

        $build = function ($parentId) use (&$build, $points) {
            return $points
            ->where('parent_id', $parentId)
            ->values()
            ->map(function ($point) use ($build) {
                return [
                    'point_id' => $point->point_id,
                    'content' => $point->content,
                    'children' => $build($point->point_id),
                ];
            })
            ->all();
        };

        return $build(null);
    }

    /**
     * Типовые пункты договора на всех поддерживаемых языках: ['ru' => [...], 'kk' => [...]].
     */
    public function get_contract_typical_points_by_lang()
    {
        $result = [];

        foreach (self::DOCUMENT_LANG_IDS as $lang => $lang_id) {
            $result[$lang] = $this->get_contract_typical_points($lang_id);
        }

        return $result;
    }

    // Языки, на которых может быть составлен документ (договор, соглашение): lang_tag => lang_id
    public const DOCUMENT_LANG_IDS = ['ru' => 2, 'kk' => 1];

    // Допустимый язык документа; неизвестный или отсутствующий — русский
    public function document_lang($lang)
    {
        return is_string($lang) && array_key_exists($lang, self::DOCUMENT_LANG_IDS) ? $lang : 'ru';
    }

    // lang_id выбранного языка документа (неизвестный — русский)
    public function document_lang_id($lang)
    {
        return self::DOCUMENT_LANG_IDS[$this->document_lang($lang)];
    }

    // Подпись нумерации страниц PDF на языке документа: «стр. 1/3» / «бет 1/3»
    public function page_label($lang)
    {
        return $this->document_lang($lang) === 'kk' ? 'бет' : 'стр.';
    }

    // Код языка документа по lang_id (неизвестный — русский)
    public function document_lang_by_id($lang_id)
    {
        $lang = array_search((int) $lang_id, self::DOCUMENT_LANG_IDS, true);

        return $lang === false ? 'ru' : $lang;
    }

    // Язык договора из его данных; неизвестный или отсутствующий — русский
    public function contract_lang($contract_data)
    {
        $lang = is_object($contract_data) ? ($contract_data->lang ?? null) : ($contract_data['lang'] ?? null);

        return $this->document_lang($lang);
    }

    /**
     * Типовые пункты соглашения на всех поддерживаемых языках: ['ru' => [...], 'kk' => [...]].
     * Если для языка пунктов нет — берутся русские.
     */
    public function get_agreement_typical_points_by_lang()
    {
        $result = [];

        foreach (self::DOCUMENT_LANG_IDS as $lang => $lang_id) {
            $result[$lang] = $this->get_agreement_typical_points($lang_id);
        }

        return $result;
    }

    public function get_agreement_typical_points($lang_id)
    {
        $query = AgreementTypicalPoint::where('show_status_id', 1)
        ->orderBy('sort_num', 'asc')
        ->orderBy('point_id', 'asc');

        $points = (clone $query)->where('lang_id', $lang_id)->get();

        return $points->isNotEmpty()
            ? $points
            : (clone $query)->where('lang_id', self::DOCUMENT_LANG_IDS['ru'])->get();
    }

    /**
     * Подставляет суммы договора в плейсхолдеры {prepayment} и {award}
     * во всех пунктах дерева — цифрами и прописью на языке договора.
     */
    private function fill_contract_placeholders($points, $contract_data, $lang = 'ru')
    {
        $currency = $lang === 'kk' ? 'теңге' : 'тенге';

        $formatAmount = function ($value) use ($lang, $currency) {
            $amount = (int) str_replace(' ', '', (string) $value);

            return number_format($amount, 0, '.', ' ') . ' (' . numStr($amount, $lang) . ') ' . $currency;
        };

        // Метки остались только в старых договорах, где суммы заданы полями.
        // Без суммы метку не трогаем — иначе в PDF вместо неё появился бы «0 тенге»
        $replacements = [];

        foreach (['prepayment', 'award'] as $key) {
            if (isset($contract_data->{$key}) && $contract_data->{$key} !== '') {
                $replacements['{' . $key . '}'] = $formatAmount($contract_data->{$key});
            }
        }

        if (!$replacements) {
            return $points;
        }

        $fill = function ($points) use (&$fill, $replacements) {
            foreach ($points as $point) {
                $point->content = strtr((string) ($point->content ?? ''), $replacements);

                if (!empty($point->children)) {
                    $point->children = $fill($point->children);
                }
            }

            return $points;
        };

        return $fill($points ?? []);
    }

    public function get_agreement_types($language){
        // Получаем текущего аутентифицированного пользователя
        $auth_user = auth()->user();

        // Проверяем роли пользователя
        $isAdmin = $auth_user->hasRole(['super_admin', 'admin']);
        $isMediator = $auth_user->hasRole(['mediator']);

        $agreement_types = AgreementType::leftJoin('types_of_agreements_lang', 'types_of_agreements.agreement_type_id', '=', 'types_of_agreements_lang.agreement_type_id')
        ->where('types_of_agreements_lang.lang_id', '=', $language->lang_id)
        ->where('types_of_agreements.show_status_id', '=', 1)
        ->distinct()
        ->select(
            'types_of_agreements.agreement_type_id',
            'types_of_agreements.parent_id',
            'types_of_agreements.agreement_slug',
            'types_of_agreements.agreement_type_component',
            'types_of_agreements_lang.agreement_type_name'
        );

        // Применяем фильтры ролей в зависимости от роли пользователя
        if ($isAdmin) {
            //Здесь выводим все типы соглашении
        } 
        elseif ($isMediator) {
            //Если имеет роль медиатора то только произвольные типы соглашении
            $agreement_types->whereIn('types_of_agreements.agreement_slug', ['arbitary', 'custom']);
        } 
        else{
            //Если простой пользователь то выводим только конструктор
            $agreement_types->whereNotIn('types_of_agreements.agreement_slug', ['arbitary', 'custom']);
        }

        $typesList = $agreement_types->orderBy('types_of_agreements.agreement_type_id', 'asc')
        ->orderBy('types_of_agreements_lang.agreement_type_name', 'desc')
        ->get();

        $agreementTree = $this->buildTree($typesList);

        return $agreementTree;
    }

    /**
     * Тип соглашения готов к использованию: у него есть форма на фронте
     * и шаблон PDF. Неготовые типы не показываются и не сохраняются.
     */
    public function agreement_type_ready($agreement_slug, $agreement_type_component)
    {
        if (empty($agreement_type_component)) {
            return false;
        }

        $view_slug = in_array($agreement_slug, ['arbitary', 'custom']) ? 'arbitary_custom' : $agreement_slug;

        return View::exists('agreements.' . $view_slug);
    }

    private function buildTree($agreement_types, $parent_id = null, $level = 0)
    {
        $tree = [];

        foreach ($agreement_types as $agreement_type) {
            if ($agreement_type->parent_id == $parent_id) {
                $children = $this->buildTree($agreement_types, $agreement_type->agreement_type_id, $level + 1);

                // Конечный тип без формы или шаблона PDF — скрываем; раздел, где ничего не осталось, — тоже
                if (!$children && !$this->agreement_type_ready($agreement_type->agreement_slug, $agreement_type->agreement_type_component)) {
                    continue;
                }

                $tree[] = [
                    'agreement_type_id' => $agreement_type->agreement_type_id,
                    'agreement_slug' => $agreement_type->agreement_slug,
                    'agreement_type_component' => $agreement_type->agreement_type_component,
                    'agreement_type_name' => $agreement_type->agreement_type_name,
                    'childs' => $children,
                    'level' => $level
                ];
            }
        }

        return $tree;
    }

    /* ---------- Порядок подписания ---------- */

    /**
     * Медиатор подписывает документ последним.
     *
     * true — пользователь подписывает за медиатора и ещё есть неподписанная сторона,
     * подписант которой не он сам. Подписант стороны — представитель (representative_id),
     * если сторона подписывает по доверенности, иначе сама сторона (user_id).
     * Стороны, за которые подписывает сам медиатор (например, как представитель),
     * не ждут: одна его подпись в SIGEX засчитывается им всем.
     *
     * $mode — agreement или contract.
     */
    public function mediatorMustWait($userId, $agreement, $mode)
    {
        if (!$userId || !$agreement) {
            return false;
        }

        if ($mode === 'agreement') {
            return $this->mediatorMustWaitIn('agreement_parties', 'agreement_id', $agreement->agreement_id, $userId);
        }

        $contract = MediationContract::where('agreement_id', $agreement->agreement_id)->first();

        return $contract
            ? $this->mediatorMustWaitIn('mediation_contract_parties', 'mediation_contract_id', $contract->mediation_contract_id, $userId)
            : false;
    }

    // То же по uuid документа: uuid соглашения или uuid договора (как в QR-подписи)
    public function mediatorMustWaitByUuid($userId, $uuid)
    {
        $agreement = Agreement::where('uuid', $uuid)->first();

        if ($agreement) {
            return $this->mediatorMustWait($userId, $agreement, 'agreement');
        }

        $contract = MediationContract::where('uuid', $uuid)->first();

        return $contract
            ? $this->mediatorMustWaitIn('mediation_contract_parties', 'mediation_contract_id', $contract->mediation_contract_id, $userId)
            : false;
    }

    private function mediatorMustWaitIn($table, $documentColumn, $documentId, $userId)
    {
        $signsForMediator = DB::table($table)
            ->where($documentColumn, $documentId)
            ->where('is_mediator', 1)
            ->whereNull('sigex_sign_id')
            ->whereRaw('COALESCE(representative_id, user_id) = ?', [$userId])
            ->exists();

        if (!$signsForMediator) {
            return false;
        }

        return DB::table($table)
            ->where($documentColumn, $documentId)
            ->where('is_mediator', 0)
            ->whereNull('sigex_sign_id')
            ->whereRaw('COALESCE(representative_id, user_id) <> ?', [$userId])
            ->exists();
    }
}
?>