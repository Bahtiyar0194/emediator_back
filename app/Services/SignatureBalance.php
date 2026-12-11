<?php

namespace App\Services;

use App\Models\Agreement;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Пакеты подписей медиаторов (журнал — signature_transactions, см. миграцию).
 *
 * Одна подпись — один заключённый документ: соглашение, подписанное всеми.
 * Медиатор подписывает соглашение последним (AgreementService::mediatorMustWait),
 * поэтому его подпись завершает документ:
 *   — без подписей в пакете подписать соглашение медиатор не может (blocksMediatorSigning);
 *   — когда соглашение подписано всеми, списывается одна подпись (chargeSignedAgreement).
 * Создавать соглашения можно без ограничений; сорвавшиеся сделки ничего не стоят.
 *
 * Платит медиатор соглашения (не администратор). Соглашения, созданные до запуска
 * пакетов (agreements.signature_required = 0), бесплатны.
 */
class SignatureBalance
{
    const WELCOME = 3;
    const STATUS_SIGNED = 13;

    // Начисления, которые делает администратор вручную
    const ADMIN_TYPES = ['purchase', 'grant', 'adjust'];

    // Платит ли пользователь подписями за свои соглашения
    public function isPayer(User $user): bool
    {
        return $user->hasRole('mediator') && !$user->hasRole(['super_admin', 'admin']);
    }

    public function balance(int $userId): int
    {
        return (int) DB::table('signature_transactions')->where('user_id', $userId)->sum('amount');
    }

    // Были ли начисления от администратора (покупка, подарок, исправление)
    public function hasTopUps(int $userId): bool
    {
        return DB::table('signature_transactions')
            ->where('user_id', $userId)
            ->whereIn('type', self::ADMIN_TYPES)
            ->exists();
    }

    /**
     * Кто платит за соглашение: медиатор соглашения, если он платит подписями
     * и соглашение создано после запуска пакетов. null — соглашение бесплатное.
     */
    public function payerFor(Agreement $agreement): ?User
    {
        if (!$agreement->signature_required) {
            return null;
        }

        $mediatorId = DB::table('agreement_parties')
            ->where('agreement_id', $agreement->agreement_id)
            ->where('is_mediator', 1)
            ->value('user_id');

        $mediator = $mediatorId ? User::find($mediatorId) : null;

        return $mediator && $this->isPayer($mediator) ? $mediator : null;
    }

    // Подпись за соглашение уже списана
    public function isCharged(int $agreementId): bool
    {
        return DB::table('signature_transactions')
            ->where('agreement_id', $agreementId)
            ->where('type', 'spend')
            ->exists();
    }

    /**
     * Нельзя подписать соглашение за медиатора: подписей в пакете нет.
     * $signerId — кто подписывает; проверка касается только подписи за медиатора
     * (сам медиатор или его представитель). Стороны подписывают всегда.
     */
    public function blocksMediatorSigning(int $signerId, Agreement $agreement): bool
    {
        $signsForMediator = DB::table('agreement_parties')
            ->where('agreement_id', $agreement->agreement_id)
            ->where('is_mediator', 1)
            ->whereNull('sigex_sign_id')
            ->whereRaw('COALESCE(representative_id, user_id) = ?', [$signerId])
            ->exists();

        if (!$signsForMediator) {
            return false;
        }

        $payer = $this->payerFor($agreement);

        if (!$payer || $this->isCharged($agreement->agreement_id)) {
            return false;
        }

        return $this->balance($payer->user_id) < 1;
    }

    // То же по uuid из QR-подписи: uuid соглашения (договор медиации подписывается бесплатно)
    public function blocksMediatorSigningByUuid(int $signerId, ?string $uuid): bool
    {
        $agreement = $uuid ? Agreement::where('uuid', $uuid)->first() : null;

        return $agreement ? $this->blocksMediatorSigning($signerId, $agreement) : false;
    }

    /**
     * Соглашение подписано всеми — списываем одну подпись у медиатора.
     * Повторный вызов (повторная синхронизация подписей) второй раз не списывает:
     * строка медиатора блокируется, проверка и запись — в одной транзакции.
     */
    public function chargeSignedAgreement(Agreement $agreement): void
    {
        if ((int) $agreement->status_type_id !== self::STATUS_SIGNED) {
            return;
        }

        $payer = $this->payerFor($agreement);

        if (!$payer) {
            return;
        }

        DB::transaction(function () use ($payer, $agreement) {
            DB::table('users')->where('user_id', $payer->user_id)->lockForUpdate()->first();

            if ($this->isCharged($agreement->agreement_id)) {
                return;
            }

            $this->insert($payer->user_id, 'spend', -1, ['agreement_id' => $agreement->agreement_id]);
        });
    }

    // Стартовые подписи — один раз на пользователя
    public function giveWelcome(int $userId): void
    {
        $already = DB::table('signature_transactions')
            ->where('user_id', $userId)
            ->where('type', 'welcome')
            ->exists();

        if (!$already) {
            $this->insert($userId, 'welcome', self::WELCOME);
        }
    }

    // Начисление администратором: оплаченный пакет, подарок или исправление
    public function add(int $userId, string $type, int $amount, ?string $comment, int $adminId): int
    {
        return $this->insert($userId, $type, $amount, ['comment' => $comment, 'created_by' => $adminId]);
    }

    /**
     * Соглашения медиатора, за которые ещё предстоит заплатить подписью:
     * платные, ещё не подписаны всеми. Нужно, чтобы предупредить заранее,
     * если подписей меньше, чем соглашений в работе.
     */
    public function openAgreements(int $userId): int
    {
        return DB::table('agreements as a')
            ->join('agreement_parties as p', function ($join) use ($userId) {
                $join->on('p.agreement_id', '=', 'a.agreement_id')
                    ->where('p.is_mediator', '=', 1)
                    ->where('p.user_id', '=', $userId);
            })
            ->where('a.signature_required', 1)
            ->where('a.status_type_id', '!=', self::STATUS_SIGNED)
            ->distinct()
            ->count('a.agreement_id');
    }

    /**
     * Сводка для кабинета медиатора и карточки в админке:
     * баланс, сколько израсходовано, сколько соглашений в работе и история.
     */
    public function summary(int $userId, int $historyLimit = 50): array
    {
        $rows = DB::table('signature_transactions as t')
            ->leftJoin('agreements as a', 'a.agreement_id', '=', 't.agreement_id')
            ->leftJoin('users as admin', 'admin.user_id', '=', 't.created_by')
            ->where('t.user_id', $userId)
            ->orderByDesc('t.id')
            ->select(
                't.id', 't.type', 't.amount', 't.comment', 't.created_at',
                'a.uuid as agreement_uuid',
                'admin.last_name as admin_last_name', 'admin.first_name as admin_first_name'
            )
            ->get();

        $history = $rows->map(function ($row) {
            return [
                'id' => $row->id,
                'type' => $row->type,
                'amount' => (int) $row->amount,
                'comment' => $row->comment,
                'created_at' => $row->created_at,
                'agreement_uuid' => $row->agreement_uuid,
                'admin' => $row->admin_last_name
                    ? trim($row->admin_last_name . ' ' . mb_substr((string) $row->admin_first_name, 0, 1) . '.')
                    : null,
            ];
        });

        return [
            'balance' => (int) $rows->sum('amount'),
            'spent' => $rows->where('type', 'spend')->count(),
            'open' => $this->openAgreements($userId),
            'history' => $history->take($historyLimit)->values(),
        ];
    }

    // Балансы нескольких пользователей одним запросом (отчёт по медиаторам)
    public function balances(array $userIds): array
    {
        return DB::table('signature_transactions')
            ->whereIn('user_id', $userIds)
            ->groupBy('user_id')
            ->select('user_id', DB::raw('SUM(amount) as balance'))
            ->pluck('balance', 'user_id')
            ->map(function ($value) {
                return (int) $value;
            })
            ->all();
    }

    private function insert(int $userId, string $type, int $amount, array $extra = []): int
    {
        $now = now();

        return (int) DB::table('signature_transactions')->insertGetId(array_merge([
            'user_id' => $userId,
            'type' => $type,
            'amount' => $amount,
            'created_at' => $now,
            'updated_at' => $now,
        ], $extra));
    }
}
