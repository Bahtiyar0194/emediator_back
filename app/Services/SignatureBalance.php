<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Пакеты подписей медиаторов (журнал — signature_transactions, см. миграцию).
 *
 * Платит медиатор, который сам создаёт соглашение: при создании резервируется
 * одна подпись. Израсходованной она считается, когда все стороны подписали
 * (статус 13); пока нет — администратор может вернуть её на баланс.
 * Администраторы и обычные пользователи создают соглашения бесплатно.
 */
class SignatureBalance
{
    const WELCOME = 3;
    const STATUS_SIGNED = 13;

    // Начисления, которые делает администратор вручную
    const ADMIN_TYPES = ['purchase', 'grant', 'adjust'];

    // Нужно ли пользователю платить подписью за новое соглашение
    public function isPayer(User $user): bool
    {
        return $user->hasRole('mediator') && !$user->hasRole(['super_admin', 'admin']);
    }

    public function balance(int $userId): int
    {
        return (int) DB::table('signature_transactions')->where('user_id', $userId)->sum('amount');
    }

    /**
     * Резерв подписи за новое соглашение. Вызывать внутри транзакции сохранения:
     * строка пользователя блокируется, чтобы два одновременных запроса не
     * потратили одну и ту же последнюю подпись.
     *
     * @return bool false — подписей нет, соглашение создавать нельзя
     */
    public function reserve(int $userId, int $agreementId): bool
    {
        DB::table('users')->where('user_id', $userId)->lockForUpdate()->first();

        if ($this->balance($userId) < 1) {
            return false;
        }

        $this->insert($userId, 'reserve', -1, ['agreement_id' => $agreementId]);

        return true;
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
    public function add(int $userId, string $type, int $amount, ?string $comment, int $adminId): void
    {
        $this->insert($userId, $type, $amount, ['comment' => $comment, 'created_by' => $adminId]);
    }

    /**
     * Возврат подписи за соглашение, которое не подписали все стороны.
     *
     * @return string|null причина отказа (ключ перевода) или null — вернули
     */
    public function release(int $reserveId, int $adminId): ?string
    {
        return DB::transaction(function () use ($reserveId, $adminId) {
            $reserve = DB::table('signature_transactions')->where('id', $reserveId)->lockForUpdate()->first();

            if (!$reserve || $reserve->type !== 'reserve') {
                return 'billing.release_not_found';
            }

            if (DB::table('signature_transactions')->where('released_id', $reserveId)->exists()) {
                return 'billing.release_already';
            }

            $status = $reserve->agreement_id
                ? DB::table('agreements')->where('agreement_id', $reserve->agreement_id)->value('status_type_id')
                : null;

            if ((int) $status === self::STATUS_SIGNED) {
                return 'billing.release_signed';
            }

            $this->insert($reserve->user_id, 'release', 1, [
                'agreement_id' => $reserve->agreement_id,
                'released_id' => $reserveId,
                'created_by' => $adminId,
            ]);

            return null;
        });
    }

    /**
     * Сводка для кабинета медиатора и карточки в админке:
     * баланс, сколько в резерве (соглашения ещё подписывают), израсходовано и история.
     */
    public function summary(int $userId, int $historyLimit = 50): array
    {
        $rows = DB::table('signature_transactions as t')
            ->leftJoin('agreements as a', 'a.agreement_id', '=', 't.agreement_id')
            ->leftJoin('users as admin', 'admin.user_id', '=', 't.created_by')
            ->where('t.user_id', $userId)
            ->orderByDesc('t.id')
            ->select(
                't.id', 't.type', 't.amount', 't.comment', 't.created_at', 't.released_id',
                'a.uuid as agreement_uuid', 'a.status_type_id as agreement_status',
                'admin.last_name as admin_last_name', 'admin.first_name as admin_first_name'
            )
            ->get();

        $released = $rows->where('type', 'release')->pluck('released_id')->filter()->all();

        $state = function ($row) use ($released) {
            if ($row->type !== 'reserve') {
                return null;
            }
            if (in_array($row->id, $released)) {
                return 'released';
            }

            return (int) $row->agreement_status === self::STATUS_SIGNED ? 'spent' : 'reserved';
        };

        $history = $rows->map(function ($row) use ($state) {
            return [
                'id' => $row->id,
                'type' => $row->type,
                'amount' => (int) $row->amount,
                'comment' => $row->comment,
                'created_at' => $row->created_at,
                'agreement_uuid' => $row->agreement_uuid,
                'state' => $state($row),
                'admin' => $row->admin_last_name
                    ? trim($row->admin_last_name . ' ' . mb_substr((string) $row->admin_first_name, 0, 1) . '.')
                    : null,
            ];
        });

        return [
            'balance' => (int) $rows->sum('amount'),
            'reserved' => $history->where('state', 'reserved')->count(),
            'spent' => $history->where('state', 'spent')->count(),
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

    private function insert(int $userId, string $type, int $amount, array $extra = []): void
    {
        $now = now();

        DB::table('signature_transactions')->insert(array_merge([
            'user_id' => $userId,
            'type' => $type,
            'amount' => $amount,
            'created_at' => $now,
            'updated_at' => $now,
        ], $extra));
    }
}
