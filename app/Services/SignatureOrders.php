<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Заказы пакетов подписей (таблица signature_orders, см. миграцию).
 * Оплата — переводом по Kaspi QR; поступление проверяет администратор и одобряет заказ.
 */
class SignatureOrders
{
    const PENDING = 'pending';
    const APPROVED = 'approved';
    const CANCELLED = 'cancelled';

    // Сколько неоплаченных заказов может висеть у одного медиатора
    const MAX_PENDING = 3;

    private $balance;

    public function __construct(SignatureBalance $balance)
    {
        $this->balance = $balance;
    }

    // Пакеты для медиатора — только активные: [{id, signatures, price, recommended}]
    public function packages(): array
    {
        return $this->packagesQuery()->where('is_active', true)->get()
            ->map(function ($row) {
                return $this->formatPackage($row);
            })
            ->all();
    }

    // Все пакеты, включая скрытые, — для администратора
    public function allPackages(): array
    {
        return $this->packagesQuery()->get()
            ->map(function ($row) {
                return $this->formatPackage($row) + ['is_active' => (bool) $row->is_active];
            })
            ->all();
    }

    // Сохранить пакет: новый ($id = null) или изменить существующий.
    // Рекомендуемый пакет может быть только один — у остальных отметка снимается
    public function savePackage(?int $id, int $signatures, int $price, bool $isActive, bool $isRecommended): void
    {
        DB::transaction(function () use ($id, $signatures, $price, $isActive, $isRecommended) {
            if ($isRecommended) {
                DB::table('signature_packages')->where('id', '!=', (int) $id)->update(['is_recommended' => false]);
            }

            $data = [
                'signatures' => $signatures,
                'price' => $price,
                'is_active' => $isActive,
                'is_recommended' => $isRecommended,
                'updated_at' => now(),
            ];

            if ($id) {
                DB::table('signature_packages')->where('id', $id)->update($data);
            } else {
                DB::table('signature_packages')->insert($data + ['created_at' => now()]);
            }
        });
    }

    // Удаление безопасно: заказы хранят свою копию подписей и цены
    public function deletePackage(int $id): void
    {
        DB::table('signature_packages')->where('id', $id)->delete();
    }

    // Номер заказа, который медиатор называет при оплате: 0007
    public static function number(int $id): string
    {
        return str_pad((string) $id, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Новый заказ. Повторный заказ того же пакета, пока прошлый не оплачен,
     * возвращает прошлый — двойное нажатие не плодит заказы.
     *
     * @return array|string заказ или ключ перевода ошибки
     */
    public function create(int $userId, int $packageId)
    {
        $package = collect($this->packages())->firstWhere('id', $packageId);

        if (!$package) {
            return 'billing.order_package_unknown';
        }

        return DB::transaction(function () use ($userId, $package) {
            DB::table('users')->where('user_id', $userId)->lockForUpdate()->first();

            $pending = DB::table('signature_orders')
                ->where('user_id', $userId)
                ->where('status', self::PENDING)
                ->get();

            $same = $pending->first(function ($order) use ($package) {
                return (int) $order->signatures === $package['signatures'] && (int) $order->price === $package['price'];
            });

            if ($same) {
                return $this->format($same);
            }

            if ($pending->count() >= self::MAX_PENDING) {
                return 'billing.order_too_many';
            }

            $now = now();
            $id = DB::table('signature_orders')->insertGetId([
                'user_id' => $userId,
                'signatures' => $package['signatures'],
                'price' => $package['price'],
                'status' => self::PENDING,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            app(UserNotifier::class)->orderNew($userId);

            return $this->format(DB::table('signature_orders')->where('id', $id)->first());
        });
    }

    // Неоплаченные заказы медиатора — для кабинета
    public function pendingFor(int $userId): array
    {
        return DB::table('signature_orders')
            ->where('user_id', $userId)
            ->where('status', self::PENDING)
            ->orderByDesc('id')
            ->get()
            ->map(function ($row) {
                return $this->format($row);
            })
            ->all();
    }

    const ADMIN_LIST_LIMIT = 200;

    /**
     * Заказы для администратора: по статусу, медиатору или поиску по ФИО/номеру заказа.
     *
     * @return array{orders: array, total: int, limit: int}
     */
    public function listForAdmin(?string $status, ?int $userId = null, ?string $search = null): array
    {
        $search = trim((string) $search);

        $query = DB::table('signature_orders as o')
            ->join('users as u', 'u.user_id', '=', 'o.user_id')
            ->leftJoin('users as a', 'a.user_id', '=', 'o.processed_by')
            ->when($status, function ($query) use ($status) {
                $query->where('o.status', $status);
            })
            ->when($userId, function ($query) use ($userId) {
                $query->where('o.user_id', $userId);
            })
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($q) use ($search) {
                    // «0007», «№7», «#7» — номер заказа
                    $number = preg_replace('/[\s№#]/u', '', $search);

                    if ($number !== '' && ctype_digit($number)) {
                        $q->orWhere('o.id', (int) $number);
                    }

                    foreach (preg_split('/\s+/u', $search) as $word) {
                        $q->orWhere('u.last_name', 'like', '%' . $word . '%')
                            ->orWhere('u.first_name', 'like', '%' . $word . '%');
                    }
                });
            });

        $total = (clone $query)->count();

        $orders = $query
            ->orderByRaw("o.status = 'pending' DESC")
            ->orderByDesc('o.id')
            ->limit(self::ADMIN_LIST_LIMIT)
            ->select(
                'o.*',
                'u.last_name',
                'u.first_name',
                'u.data',
                DB::raw("TRIM(CONCAT(COALESCE(a.last_name, ''), ' ', COALESCE(a.first_name, ''))) as admin")
            )
            ->get()
            ->map(function ($row) {
                // Контакты медиатора хранятся зашифрованными в users.data
                $contacts = null;

                try {
                    $contacts = $row->data ? json_decode(Crypt::decryptString($row->data)) : null;
                } catch (\Throwable $e) {
                    $contacts = null;
                }

                return array_merge($this->format($row), [
                    'user_id' => (int) $row->user_id,
                    'user_name' => trim($row->last_name . ' ' . $row->first_name),
                    'phone' => $contacts->phone ?? null,
                    'email' => $contacts->email ?? null,
                    'admin' => $row->admin ?: null,
                    'comment' => $row->comment,
                    'processed_at' => $row->processed_at,
                ]);
            })
            ->all();

        return ['orders' => $orders, 'total' => $total, 'limit' => self::ADMIN_LIST_LIMIT];
    }

    /**
     * Одобрить: деньги поступили — начисляем подписи.
     *
     * @return string|null ключ перевода ошибки или null — одобрено
     */
    public function approve(int $orderId, int $adminId): ?string
    {
        return DB::transaction(function () use ($orderId, $adminId) {
            $order = DB::table('signature_orders')->where('id', $orderId)->lockForUpdate()->first();

            if (!$order) {
                return 'billing.order_not_found';
            }

            if ($order->status !== self::PENDING) {
                return 'billing.order_processed';
            }

            $comment = __('billing.order_comment', [
                'number' => self::number($order->id),
                'price' => number_format($order->price, 0, '', ' '),
            ]);

            $transactionId = $this->balance->add((int) $order->user_id, 'purchase', (int) $order->signatures, $comment, $adminId);

            DB::table('signature_orders')->where('id', $orderId)->update([
                'status' => self::APPROVED,
                'processed_by' => $adminId,
                'processed_at' => now(),
                'transaction_id' => $transactionId,
                'updated_at' => now(),
            ]);

            app(UserNotifier::class)->orderDecision((int) $order->user_id, 'order_paid');

            return null;
        });
    }

    /**
     * Отменить неоплаченный заказ. Медиатор — только свой ($ownerId), администратор — любой.
     *
     * @return string|null ключ перевода ошибки или null — отменён
     */
    public function cancel(int $orderId, int $byUserId, ?int $ownerId = null, ?string $comment = null): ?string
    {
        return DB::transaction(function () use ($orderId, $byUserId, $ownerId, $comment) {
            $order = DB::table('signature_orders')->where('id', $orderId)->lockForUpdate()->first();

            if (!$order || ($ownerId !== null && (int) $order->user_id !== $ownerId)) {
                return 'billing.order_not_found';
            }

            if ($order->status !== self::PENDING) {
                return 'billing.order_processed';
            }

            DB::table('signature_orders')->where('id', $orderId)->update([
                'status' => self::CANCELLED,
                'comment' => $comment,
                'processed_by' => $byUserId,
                'processed_at' => now(),
                'updated_at' => now(),
            ]);

            // Отменил администратор — медиатору сообщаем; свой заказ он отменил сам
            if ($ownerId === null && (int) $order->user_id !== $byUserId) {
                app(UserNotifier::class)->orderDecision((int) $order->user_id, 'order_cancelled');
            }

            return null;
        });
    }

    public function pendingCount(): int
    {
        return DB::table('signature_orders')->where('status', self::PENDING)->count();
    }

    private function packagesQuery()
    {
        return DB::table('signature_packages')->orderBy('signatures');
    }

    private function formatPackage($row): array
    {
        return [
            'id' => (int) $row->id,
            'signatures' => (int) $row->signatures,
            'price' => (int) $row->price,
            'recommended' => (bool) $row->is_recommended,
        ];
    }

    private function format($row): array
    {
        return [
            'id' => (int) $row->id,
            'number' => self::number((int) $row->id),
            'signatures' => (int) $row->signatures,
            'price' => (int) $row->price,
            'status' => $row->status,
            'created_at' => $row->created_at,
        ];
    }
}
