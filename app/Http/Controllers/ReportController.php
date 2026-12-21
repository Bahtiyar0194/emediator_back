<?php

namespace App\Http\Controllers;

use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Отчёты для администратора. Только агрегаты и ФИО медиаторов —
 * без данных сторон и содержимого документов.
 */
class ReportController extends Controller
{
    // Полностью подписанное соглашение (подписали все стороны и медиатор)
    const STATUS_SIGNED = 13;

    // Сколько месяцев показывать в динамике (включая выбранный)
    const TREND_MONTHS = 12;

    /**
     * Медиаторы за месяц: кто провёл медиации, объединения, активация и удержание.
     *
     * «Медиация» — соглашение, подписанное всеми; её месяц — по последней подписи.
     * «Активный медиатор» — провёл хотя бы одну такую медиацию в этом месяце.
     * «В системе с» — дата появления пользователя (users.created_at): запись медиатора
     * пересоздаётся при каждом сохранении карточки пользователя, её дата ненадёжна.
     *
     * GET reports/mediators?month=YYYY-MM (по умолчанию — текущий месяц)
     */
    public function mediators(Request $request)
    {
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', (string) $request->month)
            ? $request->month
            : Carbon::now()->format('Y-m');

        $start = Carbon::createFromFormat('Y-m-d H:i:s', "$month-01 00:00:00");
        $end = $start->copy()->addMonth();
        $prevStart = $start->copy()->subMonth();

        // Месяц ещё идёт: сравниваем не с целым прошлым месяцем, а с тем же периодом в нём
        // (1–10 ноября против 1–10 декабря) — иначе в начале месяца отчёт показывает ложное падение
        $now = Carbon::now();
        $inProgress = $now->gte($start) && $now->lt($end);
        $prevCutoff = $inProgress
            ? $prevStart->copy()->addSeconds($start->diffInSeconds($now))->min($start)
            : $start->copy();

        $inRange = function ($value, Carbon $from, Carbon $to) {
            return $value !== null && $value >= $from->toDateTimeString() && $value < $to->toDateTimeString();
        };

        // Подписанные всеми соглашения: медиатор и дата последней подписи
        $completed = DB::table('agreements as a')
            ->join(DB::raw('(SELECT agreement_id, MAX(signed_at) AS completed_at FROM agreement_parties GROUP BY agreement_id) done'), 'done.agreement_id', '=', 'a.agreement_id')
            ->leftJoin('agreement_parties as mp', function ($join) {
                $join->on('mp.agreement_id', '=', 'a.agreement_id')->where('mp.is_mediator', '=', 1);
            })
            ->where('a.status_type_id', self::STATUS_SIGNED)
            ->select('a.agreement_id', 'mp.user_id as mediator_id', 'done.completed_at')
            ->get()
            ->unique('agreement_id');

        // Созданные в выбранном месяце соглашения (в том числе ещё не подписанные)
        $created = DB::table('agreements as a')
            ->leftJoin('agreement_parties as mp', function ($join) {
                $join->on('mp.agreement_id', '=', 'a.agreement_id')->where('mp.is_mediator', '=', 1);
            })
            ->where('a.created_at', '>=', $start->toDateTimeString())
            ->where('a.created_at', '<', $end->toDateTimeString())
            ->select('a.agreement_id', 'mp.user_id as mediator_id')
            ->get()
            ->unique('agreement_id');

        $mediators = DB::table('mediators as m')
            ->join('users as u', 'u.user_id', '=', 'm.user_id')
            ->select(
                'm.user_id',
                'u.last_name',
                'u.first_name',
                'u.given_name',
                'm.association_name_short',
                'm.association_name_full',
                'm.status_type_id',
                'u.created_at as since'
            )
            ->get()
            ->unique('user_id')
            ->values();

        $byMediator = $completed->groupBy('mediator_id');
        $createdByMediator = $created->groupBy('mediator_id');

        // Строки медиаторов — только те, кто был в системе к концу месяца
        $rows = $mediators
            ->filter(function ($m) use ($end) {
                return $m->since === null || $m->since < $end->toDateTimeString();
            })
            ->map(function ($m) use ($byMediator, $createdByMediator, $start, $end, $prevStart, $inRange) {
                $done = collect($byMediator->get($m->user_id, []))
                    ->filter(function ($a) use ($end) {
                        return $a->completed_at !== null && $a->completed_at < $end->toDateTimeString();
                    });

                $dates = $done->pluck('completed_at')->sort()->values();

                return [
                    'user_id' => $m->user_id,
                    'last_name' => $m->last_name,
                    'first_name' => $m->first_name,
                    'given_name' => $m->given_name,
                    'association_short' => $m->association_name_short,
                    'association_full' => $m->association_name_full,
                    'in_registry' => (int) $m->status_type_id === 1,
                    'since' => $m->since,
                    'signed_in_month' => $done->filter(function ($a) use ($start, $end, $inRange) {
                        return $inRange($a->completed_at, $start, $end);
                    })->count(),
                    'signed_prev_month' => $done->filter(function ($a) use ($prevStart, $start, $inRange) {
                        return $inRange($a->completed_at, $prevStart, $start);
                    })->count(),
                    'created_in_month' => count($createdByMediator->get($m->user_id, [])),
                    'signed_total' => $done->count(),
                    'first_signed_at' => $dates->first(),
                    'last_signed_at' => $dates->last(),
                ];
            })
            // Отключённый медиатор — только если у него есть соглашения
            ->filter(function ($row) {
                return $row['in_registry'] || $row['signed_total'] > 0 || $row['created_in_month'] > 0;
            })
            ->sort(function ($a, $b) {
                return [$b['signed_in_month'], $b['signed_total'], $a['last_name']]
                    <=> [$a['signed_in_month'], $a['signed_total'], $b['last_name']];
            })
            ->values();

        // Остаток подписей в пакете (у администраторов пакета нет — null)
        $balanceService = app(\App\Services\SignatureBalance::class);
        $balances = $balanceService->balances($rows->pluck('user_id')->all());
        $admins = DB::table('users_roles as r')
            ->join('types_of_user_roles as t', 't.role_type_id', '=', 'r.role_type_id')
            ->whereIn('t.role_type_slug', ['owner', 'super_admin', 'admin'])
            ->pluck('r.user_id')
            ->map(function ($id) {
                return (int) $id;
            })
            ->all();

        $rows = $rows->map(function ($row) use ($balances, $admins) {
            $row['balance'] = in_array((int) $row['user_id'], $admins, true) ? null : ($balances[$row['user_id']] ?? 0);

            return $row;
        });

        $activeNow = $rows->where('signed_in_month', '>', 0)->pluck('user_id');
        $activePrev = $rows->where('signed_prev_month', '>', 0)->pluck('user_id');

        $summary = [
            'signed' => $completed->filter(function ($a) use ($start, $end, $inRange) {
                return $inRange($a->completed_at, $start, $end);
            })->count(),
            'signed_prev' => $completed->filter(function ($a) use ($prevStart, $start, $inRange) {
                return $inRange($a->completed_at, $prevStart, $start);
            })->count(),
            // Прошлый месяц за тот же период (для незаконченного месяца; иначе — весь месяц)
            'signed_prev_same_period' => $completed->filter(function ($a) use ($prevStart, $prevCutoff, $inRange) {
                return $inRange($a->completed_at, $prevStart, $prevCutoff);
            })->count(),
            'created' => $created->count(),
            'mediators' => $rows->count(),
            'active' => $activeNow->count(),
            'active_prev' => $activePrev->count(),
            // Удержание: из активных в прошлом месяце — активны и в этом
            'retained' => $activePrev->intersect($activeNow)->count(),
            // Активация: провели хотя бы одну медиацию за всё время (к концу месяца)
            'activated' => $rows->where('signed_total', '>', 0)->count(),
            'new' => $rows->filter(function ($r) use ($start, $end, $inRange) {
                return $inRange($r['since'], $start, $end);
            })->count(),
        ];

        // Объединения медиаторов
        $associations = $rows
            ->groupBy(function ($r) {
                return trim((string) $r['association_short']) ?: '—';
            })
            ->map(function ($group, $name) {
                return [
                    'name' => $name,
                    'full_name' => $group->pluck('association_full')->filter()->first(),
                    'mediators' => $group->count(),
                    'active' => $group->where('signed_in_month', '>', 0)->count(),
                    'activated' => $group->where('signed_total', '>', 0)->count(),
                    'signed_in_month' => $group->sum('signed_in_month'),
                    'signed_total' => $group->sum('signed_total'),
                ];
            })
            ->sort(function ($a, $b) {
                return [$b['signed_in_month'], $b['mediators'], $a['name']]
                    <=> [$a['signed_in_month'], $a['mediators'], $b['name']];
            })
            ->values();

        // Первый месяц с данными — нижняя граница выбора месяца и начала графика
        $firstMonth = DB::table('agreements')->min('created_at');
        $firstMonth = $firstMonth ? substr($firstMonth, 0, 7) : $month;

        // Динамика за 12 месяцев, заканчивая выбранным; месяцы до запуска платформы не показываем
        $trend = [];

        for ($i = self::TREND_MONTHS - 1; $i >= 0; $i--) {
            $from = $start->copy()->subMonths($i);
            $to = $from->copy()->addMonth();

            if ($from->format('Y-m') < $firstMonth && $i > 0) {
                continue;
            }

            $inMonth = $completed->filter(function ($a) use ($from, $to, $inRange) {
                return $inRange($a->completed_at, $from, $to);
            });

            $trend[] = [
                'month' => $from->format('Y-m'),
                'signed' => $inMonth->count(),
                'active' => $inMonth->pluck('mediator_id')->filter()->unique()->count(),
                // Месяц ещё идёт — столбец неполный
                'partial' => $now->gte($from) && $now->lt($to),
            ];
        }

        return response()->json([
            'month' => $month,
            'first_month' => $firstMonth,
            // Месяц ещё идёт: данные на эту дату
            'in_progress' => $inProgress,
            'as_of' => $inProgress ? $now->toDateString() : null,
            'summary' => $summary,
            'trend' => $trend,
            'associations' => $associations,
            'mediators' => $rows,
        ], 200);
    }
}
