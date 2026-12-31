<?php

namespace App\Services;

use App\Models\Language;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Каталог медиаторов на главной (договор присоединения, раздел 8).
 *
 * В каталоге — медиатор, который:
 *   — дал отдельное согласие на публикацию (переключатель в профиле);
 *   — активен сам и как медиатор, заполнил анкету полностью, приложил скан сертификата и фото;
 *   — подписал договор присоединения текущей редакции (самому оператору — ИП — не нужно).
 *
 * Порядок — единый для всех (пункт 8.5 договора): по числу медиаций (соглашений, подписанных всеми),
 * при равенстве — перемешивание, которое меняется раз в сутки и стабильно в течение дня
 * (чтобы «Показать ещё» не повторял и не терял карточки).
 *
 * Наружу — только то, что разрешает пункт 8.1. ИИН, почта и скан сертификата не отдаются (пункт 8.2),
 * телефон — отдельным запросом по кнопке.
 */
class MediatorCatalog
{
    const STATUS_ACTIVE = 1;
    const AGREEMENT_SIGNED = 13;
    const CACHE_SECONDS = 60;

    // Чего не хватает для каталога — ключи для подсказки в профиле
    const REQUIREMENTS = ['consent', 'active', 'profile', 'certificate', 'photo', 'contract'];

    /** Медиаторы каталога в порядке показа */
    public function list(Language $language): array
    {
        return Cache::remember($this->cacheKey($language->lang_tag), self::CACHE_SECONDS, function () use ($language) {
            $rows = $this->listed()
                ->select(
                    'm.id', 'u.user_id', 'u.last_name', 'u.first_name', 'u.given_name', 'u.avatar',
                    'm.association_name_short', 'm.association_name_full', 'm.cert_num', 'm.cert_date', 'm.registry_url',
                    'm.location_id', 'm.languages', 'm.specializations', 'm.about'
                )
                ->selectSub($this->mediationsSql(), 'mediations')
                ->get();

            $rows = $this->order($rows, now()->toDateString());

            $cities = $this->cities($rows->pluck('location_id')->filter()->unique()->all(), $language);
            $ratings = app(MediatorRatings::class)->summaries($rows->pluck('user_id')->map(fn ($id) => (int) $id)->all());

            return $rows->map(function ($row) use ($cities, $ratings) {
                $rating = $ratings[(int) $row->user_id] ?? null;

                return [
                    'id' => (int) $row->id,
                    'name' => trim(implode(' ', array_filter([$row->last_name, $row->first_name, $row->given_name]))),
                    'avatar' => $row->avatar,
                    'association_name_short' => $row->association_name_short,
                    'association_name_full' => $row->association_name_full,
                    'cert_num' => $row->cert_num,
                    'cert_date' => substr((string) $row->cert_date, 0, 10),
                    'registry_url' => $row->registry_url,
                    'location_id' => (int) $row->location_id,
                    'city' => $cities[(int) $row->location_id] ?? null,
                    'languages' => json_decode((string) $row->languages, true) ?: [],
                    'specializations' => json_decode((string) $row->specializations, true) ?: [],
                    'about' => $row->about,
                    'mediations' => (int) $row->mediations,
                    // Средняя оценка — от MIN_SHOWN оценок (пункт 8.6), иначе null
                    'rating' => $rating && $rating['average'] !== null ? $rating : null,
                ];
            })->values()->all();
        });
    }

    /** Телефон медиатора из каталога — по кнопке «Показать телефон»; null — его нет в каталоге */
    public function phone(int $mediatorId): ?string
    {
        $data = $this->listed()->where('m.id', $mediatorId)->value('u.data');

        if (!$data) {
            return null;
        }

        return json_decode(Crypt::decryptString($data))->phone ?? null;
    }

    /**
     * Для профиля медиатора: включено ли согласие, показывается ли профиль
     * и чего не хватает (ключи из REQUIREMENTS).
     */
    public function forProfile(User $user): ?array
    {
        $mediator = DB::table('mediators')->where('user_id', $user->user_id)->orderBy('id')->first();

        if (!$mediator || !$user->hasRole('mediator')) {
            return null;
        }

        $missing = [];

        if (!$mediator->catalog_visible) {
            $missing[] = 'consent';
        }

        if ((int) $mediator->status_type_id !== self::STATUS_ACTIVE || (int) $user->status_type_id !== self::STATUS_ACTIVE) {
            $missing[] = 'active';
        }

        if (!$this->profileComplete($mediator)) {
            $missing[] = 'profile';
        }

        if (!$mediator->cert_file) {
            $missing[] = 'certificate';
        }

        if (!$user->avatar) {
            $missing[] = 'photo';
        }

        if (!$this->contractSigned($user)) {
            $missing[] = 'contract';
        }

        return [
            'visible' => (bool) $mediator->catalog_visible,
            'listed' => !$missing,
            'missing' => $missing,
            // Свои оценки: число всегда, средняя — от MediatorRatings::MIN_SHOWN
            'rating' => app(MediatorRatings::class)->summary((int) $user->user_id),
            'rating_min' => MediatorRatings::MIN_SHOWN,
        ];
    }

    /** Согласие на публикацию: включить или отозвать (пункт 8.3) */
    public function setVisible(User $user, bool $visible): bool
    {
        $mediator = DB::table('mediators')->where('user_id', $user->user_id)->orderBy('id')->first();

        if (!$mediator || !$user->hasRole('mediator')) {
            return false;
        }

        DB::table('mediators')->where('id', $mediator->id)->update([
            'catalog_visible' => $visible,
            'catalog_consent_at' => $visible ? now() : null,
            'updated_at' => now(),
        ]);

        $this->forget();

        if ($visible) {
            app(UserNotifier::class)->markCatalogInviteRead((int) $user->user_id);
        }

        return true;
    }

    /**
     * Приглашение в каталог: медиатору, у которого выполнено всё, кроме согласия, —
     * уведомление в колокольчике. Один раз на человека (mediators.catalog_invited_at).
     * По расписанию раз в час (catalog:invite). Возвращает число отправленных.
     */
    public function invite(): int
    {
        $rows = $this->eligible()
            ->where('m.catalog_visible', false)
            ->whereNull('m.catalog_invited_at')
            ->get(['m.id', 'u.user_id']);

        $sent = 0;

        foreach ($rows as $row) {
            DB::transaction(function () use ($row, &$sent) {
                $marked = DB::table('mediators')->where('id', $row->id)->whereNull('catalog_invited_at')
                    ->update(['catalog_invited_at' => now()]);

                if ($marked) {
                    app(UserNotifier::class)->catalogInvite((int) $row->user_id);
                    $sent++;
                }
            });
        }

        return $sent;
    }

    public function forget(): void
    {
        foreach (['ru', 'kk'] as $tag) {
            Cache::forget($this->cacheKey($tag));
        }
    }

    /* ---------- Правило попадания в каталог ---------- */

    private function listed()
    {
        return $this->eligible()->where('m.catalog_visible', true);
    }

    // Все условия каталога, кроме согласия
    private function eligible()
    {
        $query = DB::table('mediators as m')
            ->join('users as u', 'u.user_id', '=', 'm.user_id')
            // Одна запись медиатора на человека — самая ранняя, как в анкете
            ->whereRaw('m.id = (select min(m2.id) from mediators m2 where m2.user_id = m.user_id)')
            ->whereExists(function ($q) {
                $q->select(DB::raw(1))->from('users_roles as r')
                    ->whereColumn('r.user_id', 'u.user_id')
                    ->where('r.role_type_id', MediatorApplications::ROLE_MEDIATOR);
            })
            ->where('m.status_type_id', self::STATUS_ACTIVE)
            ->where('u.status_type_id', self::STATUS_ACTIVE)
            ->whereNotNull('u.avatar')->where('u.avatar', '<>', '')
            ->whereNotNull('m.cert_file');

        foreach (['association_name_short', 'association_name_full', 'cert_num', 'about'] as $field) {
            $query->whereNotNull("m.$field")->where("m.$field", '<>', '');
        }

        $query->whereNotNull('m.cert_date')->whereNotNull('m.location_id');

        foreach (['languages', 'specializations'] as $field) {
            $query->whereNotNull("m.$field")->whereNotIn("m.$field", ['', '[]', 'null']);
        }

        $operatorIin = JoiningContracts::operatorIin();

        return $query->where(function ($q) use ($operatorIin) {
            $q->whereExists($this->signedContract());

            if ($operatorIin) {
                $q->orWhere('u.iin', $operatorIin);
            }
        });
    }

    private function signedContract()
    {
        return DB::table('joining_contracts as jc')
            ->select(DB::raw(1))
            ->whereColumn('jc.user_id', 'u.user_id')
            ->where('jc.version', config('joining_contract.version'))
            ->whereNotNull('jc.signed_at')
            ->whereNull('jc.terminated_at');
    }

    private function profileComplete($mediator): bool
    {
        foreach (['association_name_short', 'association_name_full', 'cert_num', 'cert_date', 'location_id', 'about'] as $field) {
            if (trim((string) $mediator->$field) === '') {
                return false;
            }
        }

        return (bool) json_decode((string) $mediator->languages, true)
            && (bool) json_decode((string) $mediator->specializations, true);
    }

    private function contractSigned(User $user): bool
    {
        $operatorIin = JoiningContracts::operatorIin();

        if ($operatorIin && (string) $user->iin === $operatorIin) {
            return true;
        }

        return DB::table('joining_contracts')
            ->where('user_id', $user->user_id)
            ->where('version', config('joining_contract.version'))
            ->whereNotNull('signed_at')
            ->whereNull('terminated_at')
            ->exists();
    }

    /* ---------- Порядок ---------- */

    /**
     * По числу медиаций по убыванию; при равенстве — по хешу «день + id»:
     * каждый день свой порядок, но в течение дня он одинаков.
     */
    public function order($rows, string $day)
    {
        return $rows->sort(function ($a, $b) use ($day) {
            return [(int) $b->mediations, $this->dailyKey($day, (int) $a->id)]
                <=> [(int) $a->mediations, $this->dailyKey($day, (int) $b->id)];
        })->values();
    }

    private function dailyKey(string $day, int $id): string
    {
        return md5($day . ':' . $id);
    }

    // Медиации: соглашения, подписанные всеми, где человек — медиатор
    private function mediationsSql()
    {
        return DB::table('agreements as a')
            ->join('agreement_parties as p', 'p.agreement_id', '=', 'a.agreement_id')
            ->whereColumn('p.user_id', 'u.user_id')
            ->where('p.is_mediator', 1)
            ->where('a.status_type_id', self::AGREEMENT_SIGNED)
            ->selectRaw('count(distinct a.agreement_id)');
    }

    /* ---------- Город ---------- */

    // Название города; район — вместе с городом: «Алматы, Бостандыкский район»
    private function cities(array $ids, Language $language): array
    {
        if (!$ids) {
            return [];
        }

        $rows = DB::table('locations as l')
            ->join('types_of_locations as t', 't.location_type_id', '=', 'l.location_type_id')
            ->leftJoin('locations_lang as n', function ($join) use ($language) {
                $join->on('n.location_id', '=', 'l.location_id')->where('n.lang_id', '=', $language->lang_id);
            })
            ->leftJoin('locations_lang as pn', function ($join) use ($language) {
                $join->on('pn.location_id', '=', 'l.parent_id')->where('pn.lang_id', '=', $language->lang_id);
            })
            ->whereIn('l.location_id', $ids)
            ->get(['l.location_id', 't.location_type_slug', 'n.location_name', 'pn.location_name as parent_name']);

        $cities = [];

        foreach ($rows as $row) {
            $cities[(int) $row->location_id] = $row->location_type_slug === 'district' && $row->parent_name
                ? $row->parent_name . ', ' . $row->location_name
                : $row->location_name;
        }

        return $cities;
    }

    private function cacheKey(string $tag): string
    {
        return 'mediator_catalog:' . config('joining_contract.version') . ':' . $tag;
    }
}
