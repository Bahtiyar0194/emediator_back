<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Оценки медиаторов (договор присоединения, пункты 8.6–8.7).
 *
 *  — Оценивает тот, кто подписывал соглашение за сторону: сама сторона, представитель или директор.
 *    Один человек — одна оценка по соглашению, даже если подписывал за несколько сторон.
 *  — Только соглашения, подписанные всеми после запуска оценок: строка-приглашение создаётся
 *    в момент, когда соглашение подписано всеми (open). Старых строк нет — старые не оценить.
 *  — Без текста, 1–5 звёзд, один раз, изменить нельзя.
 *  — Средняя показывается в каталоге и медиатору, когда оценок не меньше MIN_SHOWN.
 *    Кто и как оценил, медиатор не видит никогда.
 *  — Владелец и главный администратор могут исключить оценку после проверки (пункт 8.7).
 */
class MediatorRatings
{
    const MIN_SHOWN = 3;
    const AGREEMENT_SIGNED = 13;

    /**
     * Соглашение подписано всеми: кто может оценить медиатора. Возвращает их user_id.
     */
    public function open(int $agreementId): array
    {
        $parties = DB::table('agreement_parties')->where('agreement_id', $agreementId)
            ->get(['user_id', 'representative_id', 'is_mediator']);

        $mediatorId = (int) optional($parties->firstWhere('is_mediator', 1))->user_id;

        if (!$mediatorId) {
            return [];
        }

        $raters = $parties->where('is_mediator', '!=', 1)
            ->map(fn ($party) => (int) ($party->representative_id ?: $party->user_id))
            ->filter(fn ($id) => $id > 0 && $id !== $mediatorId)
            ->unique()->values()->all();

        DB::table('mediator_ratings')->insertOrIgnore(array_map(fn ($raterId) => [
            'agreement_id' => $agreementId,
            'mediator_id' => $mediatorId,
            'rater_id' => $raterId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $raters));

        return $raters;
    }

    // Блок оценки в открытом соглашении: null — этому человеку оценивать нечего
    public function forAgreement(int $agreementId, int $userId): ?array
    {
        $row = DB::table('mediator_ratings')->where('agreement_id', $agreementId)->where('rater_id', $userId)->first();

        return $row ? ['stars' => $row->stars === null ? null : (int) $row->stars] : null;
    }

    /**
     * Поставить оценку. false — оценивать нечего или оценка уже стоит (изменить нельзя).
     */
    public function rate(int $agreementId, int $userId, int $stars): bool
    {
        $updated = DB::table('mediator_ratings')
            ->where('agreement_id', $agreementId)
            ->where('rater_id', $userId)
            ->whereNull('stars')
            ->update(['stars' => $stars, 'rated_at' => now(), 'updated_at' => now()]);

        if ($updated) {
            app(MediatorCatalog::class)->forget();
        }

        return (bool) $updated;
    }

    /**
     * Сводка для медиатора и каталога: ['count' => n, 'average' => 4.7 или null — меньше MIN_SHOWN].
     */
    public function summary(int $mediatorId): array
    {
        return $this->summaries([$mediatorId])[$mediatorId] ?? ['count' => 0, 'average' => null];
    }

    /** То же для нескольких медиаторов сразу: [user_id => сводка] */
    public function summaries(array $mediatorIds): array
    {
        if (!$mediatorIds) {
            return [];
        }

        $rows = $this->counted()->whereIn('mediator_id', $mediatorIds)
            ->groupBy('mediator_id')
            ->selectRaw('mediator_id, count(*) as total, avg(stars) as average')
            ->get();

        $result = [];

        foreach ($rows as $row) {
            $result[(int) $row->mediator_id] = [
                'count' => (int) $row->total,
                'average' => (int) $row->total >= self::MIN_SHOWN ? round((float) $row->average, 1) : null,
            ];
        }

        return $result;
    }

    /* ---------- Администрирование (пункт 8.7) ---------- */

    // Все оценки медиатора с оценившими — только для проверки владельцем и главным администратором
    public function forAdmin(int $mediatorId): array
    {
        $rows = DB::table('mediator_ratings as r')
            ->join('users as u', 'u.user_id', '=', 'r.rater_id')
            ->join('agreements as a', 'a.agreement_id', '=', 'r.agreement_id')
            ->where('r.mediator_id', $mediatorId)
            ->whereNotNull('r.stars')
            ->orderByDesc('r.rated_at')->orderByDesc('r.id')
            ->get(['r.id', 'r.stars', 'r.rated_at', 'r.excluded_at', 'u.last_name', 'u.first_name', 'u.given_name', 'a.created_at as agreement_date']);

        return [
            'summary' => $this->summary($mediatorId),
            'items' => $rows->map(fn ($row) => [
                'id' => (int) $row->id,
                'stars' => (int) $row->stars,
                'rated_at' => $row->rated_at,
                'excluded' => $row->excluded_at !== null,
                'rater' => trim(implode(' ', array_filter([$row->last_name, $row->first_name, $row->given_name]))),
                'agreement_date' => substr((string) $row->agreement_date, 0, 10),
            ])->all(),
        ];
    }

    // Исключить оценку или вернуть её. Возвращает user_id медиатора; null — оценки нет
    public function setExcluded(int $ratingId, bool $excluded, int $adminId): ?int
    {
        $row = DB::table('mediator_ratings')->where('id', $ratingId)->whereNotNull('stars')->first();

        if (!$row) {
            return null;
        }

        DB::table('mediator_ratings')->where('id', $ratingId)->update([
            'excluded_at' => $excluded ? now() : null,
            'excluded_by' => $excluded ? $adminId : null,
            'updated_at' => now(),
        ]);

        app(MediatorCatalog::class)->forget();

        return (int) $row->mediator_id;
    }

    // Оценки, которые идут в счёт: поставлены и не исключены
    private function counted()
    {
        return DB::table('mediator_ratings')->whereNotNull('stars')->whereNull('excluded_at');
    }
}
