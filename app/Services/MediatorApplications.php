<?php

namespace App\Services;

use App\Models\Mediator;
use App\Models\User;
use App\Support\CertificateFiles;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Заявки медиаторов (таблица mediator_applications, статусы — в миграции).
 * У человека одновременно не больше одной незавершённой заявки (pending или returned).
 */
class MediatorApplications
{
    const PENDING = 'pending';
    const RETURNED = 'returned';
    const SIGNING = 'signing'; // одобрена, роль — после подписи договора присоединения
    const APPROVED = 'approved';
    const REJECTED = 'rejected';

    const ROLE_MEDIATOR = 3;
    const ROLE_USER = 4;
    const STATUS_ACTIVE = 1;

    const LANGUAGES = ['kk', 'ru', 'en'];
    const SPECIALIZATIONS = ['family', 'civil', 'labor', 'business', 'consumer', 'criminal', 'administrative'];

    // Поля анкеты, которые попадают в запись медиатора
    const MEDIATOR_FIELDS = [
        'association_name_short', 'association_name_full', 'cert_num', 'cert_date',
        'registry_url', 'location_id', 'languages', 'specializations', 'about',
    ];

    const ADMIN_LIST_LIMIT = 200;

    private $balance;

    public function __construct(SignatureBalance $balance)
    {
        $this->balance = $balance;
    }

    /* ---------- Кабинет ---------- */

    // Последняя заявка: незавершённая или с решением администратора
    public function latest(int $userId): ?array
    {
        $row = $this->latestRow($userId);

        return $row ? $this->format($row, $this->record($userId)) : null;
    }

    // Действующие данные медиатора (null — человек не медиатор)
    public function mediator(User $user): ?array
    {
        return $user->hasRole('mediator') ? $this->formatMediator($this->record($user->user_id)) : null;
    }

    // Скан, который можно оставить, не загружая новый: из последней заявки или действующий
    public function currentCertificate(int $userId): ?string
    {
        $row = $this->latestRow($userId);

        if ($row && $row->cert_file && $row->status !== self::APPROVED) {
            return $row->cert_file;
        }

        return optional($this->record($userId))->cert_file;
    }

    /**
     * Отправить заявку на проверку: новую или исправленную после возврата.
     *
     * @param string|null $certificate содержимое нового скана; null — остаётся прежний
     * @return array|string заявка или ключ перевода ошибки
     */
    public function submit(int $userId, array $data, ?string $certificate)
    {
        $file = $certificate === null ? null : CertificateFiles::put($certificate);
        $unused = $file; // что удалить, если заявка не сохранится

        try {
            $result = DB::transaction(function () use ($userId, $data, $file, &$unused) {
                // Двойное нажатие не создаёт две заявки
                DB::table('users')->where('user_id', $userId)->lockForUpdate()->first();

                $last = $this->latestRow($userId);

                if ($last && $last->status === self::PENDING) {
                    return 'mediator.application_pending';
                }

                if ($last && $last->status === self::SIGNING) {
                    return 'mediator.application_signing';
                }

                $values = [
                    'status' => self::PENDING,
                    'data' => Crypt::encryptString(json_encode($data)),
                    'cert_file' => $file ?? $this->currentCertificate($userId),
                    'comment' => null,
                    'processed_by' => null,
                    'processed_at' => null,
                    'submitted_at' => now(),
                    'updated_at' => now(),
                ];

                if ($last && $last->status === self::RETURNED) {
                    $id = $last->id;
                    DB::table('mediator_applications')->where('id', $id)->update($values);
                    $unused = $last->cert_file; // прежний скан этой заявки, если его заменили
                } else {
                    $id = DB::table('mediator_applications')->insertGetId($values + [
                        'user_id' => $userId,
                        'created_at' => now(),
                    ]);
                    $unused = null;
                }

                return $this->format($this->find($id));
            });
        } catch (\Throwable $e) {
            CertificateFiles::delete($file);
            throw $e;
        }

        $this->deleteUnusedCertificate($unused);

        return $result;
    }

    // Отозвать незавершённую заявку: анкета и её скан удаляются
    public function withdraw(int $userId): ?string
    {
        $file = null;

        $error = DB::transaction(function () use ($userId, &$file) {
            $row = DB::table('mediator_applications')
                ->where('user_id', $userId)
                ->whereIn('status', [self::PENDING, self::RETURNED, self::SIGNING])
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return 'mediator.application_processed';
            }

            $file = $row->cert_file;
            DB::table('mediator_applications')->where('id', $row->id)->delete();

            return null;
        });

        $this->deleteUnusedCertificate($file);

        return $error;
    }

    /* ---------- Администратор ---------- */

    public function pendingCount(): int
    {
        return DB::table('mediator_applications')->where('status', self::PENDING)->count();
    }

    public function find(int $id)
    {
        return DB::table('mediator_applications')->where('id', $id)->first();
    }

    /** @return array{applications: array, locations: object, total: int, limit: int} */
    public function listForAdmin(?string $status, ?string $search, int $langId): array
    {
        $query = DB::table('mediator_applications as p')
            ->join('users as u', 'u.user_id', '=', 'p.user_id')
            ->leftJoin('users as a', 'a.user_id', '=', 'p.processed_by')
            ->when($status, function ($query) use ($status) {
                $query->where('p.status', $status);
            });

        // Каждое слово — в фамилии или имени
        foreach (preg_split('/\s+/u', trim((string) $search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $query->where(function ($q) use ($word) {
                $q->where('u.last_name', 'like', '%' . $word . '%')
                    ->orWhere('u.first_name', 'like', '%' . $word . '%');
            });
        }

        $total = (clone $query)->count();

        $rows = $query
            // Ждущие — сверху и по очереди, обработанные — последние первыми
            ->orderByRaw("p.status = 'pending' DESC")
            ->orderByRaw("CASE WHEN p.status = 'pending' THEN p.submitted_at END ASC")
            ->orderByDesc('p.id')
            ->limit(self::ADMIN_LIST_LIMIT)
            ->select(
                'p.*', 'u.last_name', 'u.first_name', 'u.given_name', 'u.iin', 'u.avatar',
                DB::raw("TRIM(CONCAT(COALESCE(a.last_name, ''), ' ', COALESCE(a.first_name, ''))) as admin")
            )
            ->get();

        $userIds = $rows->pluck('user_id')->unique();
        $mediators = DB::table('mediators')->whereIn('user_id', $userIds)->orderBy('id')->get()
            ->unique('user_id')->keyBy('user_id');
        $withRole = DB::table('users_roles')->whereIn('user_id', $userIds)
            ->where('role_type_id', self::ROLE_MEDIATOR)->pluck('user_id')->flip();

        $applications = $rows->map(function ($row) use ($mediators, $withRole) {
            return $this->format($row, $mediators->get($row->user_id)) + [
                'user' => [
                    'user_id' => (int) $row->user_id,
                    'last_name' => $row->last_name,
                    'first_name' => $row->first_name,
                    'given_name' => $row->given_name,
                    'iin' => $row->iin,
                    'avatar' => $row->avatar,
                ],
                'is_mediator' => isset($withRole[$row->user_id]),
                // Действующие (или прежние) данные — видно, что меняется
                'current' => $this->formatMediator($mediators->get($row->user_id)),
                'admin' => $row->admin ?: null,
            ];
        });

        $locationIds = $applications->pluck('data.location_id')
            ->merge($applications->pluck('current.location_id'))->filter()->unique();

        return [
            'applications' => $applications->all(),
            'locations' => (object) DB::table('locations_lang')
                ->whereIn('location_id', $locationIds)
                ->where('lang_id', $langId)
                ->pluck('location_name', 'location_id')
                ->all(),
            'total' => $total,
            'limit' => self::ADMIN_LIST_LIMIT,
        ];
    }

    /**
     * Одобрить: данные анкеты становятся данными медиатора, новому выдаётся роль.
     * Если включён договор присоединения, новый медиатор сначала подписывает его (completeAfterContract).
     *
     * @return string|null ключ перевода ошибки или null
     */
    public function approve(int $id, int $adminId): ?string
    {
        return DB::transaction(function () use ($id, $adminId) {
            $row = DB::table('mediator_applications')->where('id', $id)->lockForUpdate()->first();

            if (!$row || $row->status !== self::PENDING) {
                return 'mediator.application_processed';
            }

            $user = User::findOrFail($row->user_id);

            if (JoiningContracts::enabled() && !$user->hasRole('mediator')) {
                $this->close($id, self::SIGNING, $adminId);
            } else {
                $this->activate($row, $user);
                $this->close($id, self::APPROVED, $adminId);
            }

            app(UserNotifier::class)->applicationDecision((int) $row->user_id, 'application_approved');

            return null;
        });
    }

    // Анкета одобренной заявки, которая ждёт подписи договора
    public function awaitingContract(int $userId): ?array
    {
        $row = $this->latestRow($userId);

        return $row && $row->status === self::SIGNING ? json_decode(Crypt::decryptString($row->data), true) : null;
    }

    // Договор подписан: новый медиатор получает роль. Внутри транзакции JoiningContracts::sign
    public function completeAfterContract(int $userId): void
    {
        $row = DB::table('mediator_applications')->where('user_id', $userId)
            ->where('status', self::SIGNING)->lockForUpdate()->first();

        // Действующий медиатор подписал договор без заявки
        if (!$row) {
            return;
        }

        $this->activate($row, User::findOrFail($userId));

        // Кто и когда одобрил, остаётся как было
        DB::table('mediator_applications')->where('id', $row->id)
            ->update(['status' => self::APPROVED, 'updated_at' => now()]);
    }

    // Вернуть на доработку или отклонить — с пояснением для медиатора.
    // Одобренную, но ещё без договора — тоже: ошибку могли заметить позже
    public function decline(int $id, string $status, string $comment, int $adminId): ?string
    {
        return DB::transaction(function () use ($id, $status, $comment, $adminId) {
            $row = DB::table('mediator_applications')->where('id', $id)->lockForUpdate()->first();

            if (!$row || !in_array($row->status, [self::PENDING, self::SIGNING], true)) {
                return 'mediator.application_processed';
            }

            $this->close($id, $status, $adminId, $comment);
            app(UserNotifier::class)->applicationDecision((int) $row->user_id, 'application_' . $status);

            return null;
        });
    }

    /* ---------- Внутреннее ---------- */

    // Перенести анкету в данные медиатора; новому — роль и стартовые подписи
    private function activate($row, User $user): void
    {
        $data = json_decode(Crypt::decryptString($row->data), true);
        $wasMediator = $user->hasRole('mediator');

        $mediator = $this->record($user->user_id) ?? new Mediator();
        $mediator->user_id = $user->user_id;

        foreach (self::MEDIATOR_FIELDS as $field) {
            $value = $data[$field] ?? null;
            $mediator->$field = is_array($value) ? json_encode($value) : $value;
        }

        $mediator->cert_file = $row->cert_file;

        // Действующему статус не меняем: заблокированный в реестре так и останется заблокированным
        if (!$wasMediator) {
            $mediator->status_type_id = self::STATUS_ACTIVE;
        }

        $mediator->save();
        $this->updateContacts($user, $data);

        if (!$wasMediator) {
            DB::table('users_roles')->insert([
                'user_id' => $user->user_id,
                'role_type_id' => self::ROLE_MEDIATOR,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ((int) $user->current_role_id === self::ROLE_USER) {
                $user->current_role_id = self::ROLE_MEDIATOR;
            }
        }

        $user->save();

        // Стартовые подписи — один раз, администраторам не нужны
        if (!$wasMediator && $this->balance->isPayer($user->fresh())) {
            $this->balance->giveWelcome($user->user_id);
        }
    }

    private function close(int $id, string $status, int $adminId, ?string $comment = null): void
    {
        DB::table('mediator_applications')->where('id', $id)->update([
            'status' => $status,
            'comment' => $comment,
            'processed_by' => $adminId,
            'processed_at' => now(),
            'updated_at' => now(),
        ]);
    }

    // Телефон и почта профиля — из анкеты; адрес — только если в профиле его ещё нет
    private function updateContacts(User $user, array $data): void
    {
        $profile = $user->data ? (json_decode(Crypt::decryptString($user->data), true) ?: []) : [];
        $profile += ['is_legal' => false];
        $profile['phone'] = $data['phone'];
        $profile['email'] = $data['email'];

        if (empty($profile['location']['id'])) {
            $profile['location'] = [
                'id' => $data['location_id'],
                'is_district' => $data['is_district'],
                'village' => null,
            ];
        }

        $user->data = Crypt::encryptString(json_encode($profile));
    }

    private function latestRow(int $userId)
    {
        return DB::table('mediator_applications')->where('user_id', $userId)->orderByDesc('id')->first();
    }

    private function record(int $userId): ?Mediator
    {
        return Mediator::where('user_id', $userId)->orderBy('id')->first();
    }

    // Скан удаляем, только если на него больше ничто не ссылается
    private function deleteUnusedCertificate(?string $file): void
    {
        if (!$file
            || DB::table('mediators')->where('cert_file', $file)->exists()
            || DB::table('mediator_applications')->where('cert_file', $file)->exists()) {
            return;
        }

        CertificateFiles::delete($file);
    }

    private function format($row, $mediator = null): array
    {
        return [
            'id' => (int) $row->id,
            'status' => $row->status,
            'data' => json_decode(Crypt::decryptString($row->data), true),
            'has_certificate' => (bool) $row->cert_file,
            // Приложен не тот скан, что действует сейчас
            'new_certificate' => $row->cert_file && $row->cert_file !== ($mediator->cert_file ?? null),
            'comment' => $row->comment,
            'submitted_at' => $row->submitted_at,
            'processed_at' => $row->processed_at,
        ];
    }

    private function formatMediator($row): ?array
    {
        if (!$row) {
            return null;
        }

        return [
            'association_name_short' => $row->association_name_short,
            'association_name_full' => $row->association_name_full,
            'cert_num' => $row->cert_num,
            'cert_date' => substr((string) $row->cert_date, 0, 10),
            'registry_url' => $row->registry_url,
            'location_id' => $row->location_id ? (int) $row->location_id : null,
            'languages' => json_decode((string) $row->languages, true) ?: [],
            'specializations' => json_decode((string) $row->specializations, true) ?: [],
            'about' => $row->about,
            'has_certificate' => (bool) $row->cert_file,
            'is_active' => (int) $row->status_type_id === self::STATUS_ACTIVE,
        ];
    }
}
