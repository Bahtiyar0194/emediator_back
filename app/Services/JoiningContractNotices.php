<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Срок подписания договора присоединения для действующих медиаторов (пункт 7.7 договора):
 * уведомление в кабинете, напоминания, а после срока — запрет новых соглашений с этим
 * медиатором до подписания. Начатые соглашения можно закончить.
 */
class JoiningContractNotices
{
    // За сколько дней до срока напомнить; 0 — срок прошёл
    const REMINDERS = [7, 1];

    private $contracts;
    private $notifier;

    public function __construct(JoiningContracts $contracts, UserNotifier $notifier)
    {
        $this->contracts = $contracts;
        $this->notifier = $notifier;
    }

    // По расписанию раз в час (joining-contract:notify). Возвращает число отправленных уведомлений
    public function send(): int
    {
        if (!JoiningContracts::enabled()) {
            return 0;
        }

        $version = config('joining_contract.version');
        $userIds = $this->contracts->unsignedMediators()->where('status_type_id', 1)->pluck('user_id');
        $notices = $this->notices($userIds);
        $sent = 0;

        foreach ($userIds as $userId) {
            $notice = $notices->get($userId);

            DB::transaction(function () use ($notice, $userId, $version, &$sent) {
                if (!$notice) {
                    $sent += $added = DB::table('joining_contract_notices')
                        ->insertOrIgnore(['user_id' => $userId, 'version' => $version, 'notified_at' => now()]);

                    if ($added) {
                        $this->notifier->joiningContract($userId, 'contract_notice');
                    }

                    return;
                }

                $reminder = $this->reminder($this->due($notice));

                // Если расписание не работало, пропущенные напоминания не догоняем: шлём одно, последнее
                if ($reminder === null || ($notice->last_reminder !== null && $notice->last_reminder <= $reminder)) {
                    return;
                }

                DB::table('joining_contract_notices')->where('id', $notice->id)->update(['last_reminder' => $reminder]);
                $this->notifier->joiningContract($userId, $reminder ? 'contract_reminder' : 'contract_overdue');
                $sent++;
            });
        }

        return $sent;
    }

    /** Медиатору, которого уведомили, но договора ещё нет: ['due' => 'Y-m-d', 'overdue' => bool] */
    public function forUser(User $user): ?array
    {
        if (!JoiningContracts::enabled()
            || !$this->contracts->unsignedMediators()->where('user_id', $user->user_id)->exists()
            || !($notice = $this->notices([$user->user_id])->first())) {
            return null;
        }

        $due = $this->due($notice);

        return ['due' => $due->toDateString(), 'overdue' => $due->isPast()];
    }

    /** user_id медиаторов, у которых срок прошёл: новые соглашения с ними не создаются */
    public function overdueIds(): array
    {
        if (!JoiningContracts::enabled()) {
            return [];
        }

        return $this->notices($this->contracts->unsignedMediators()->pluck('user_id'))
            ->filter(fn ($notice) => $this->due($notice)->isPast())
            ->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all();
    }

    /* ---------- Внутреннее ---------- */

    private function notices($userIds)
    {
        return DB::table('joining_contract_notices')->whereIn('user_id', $userIds)
            ->where('version', config('joining_contract.version'))->get()->keyBy('user_id');
    }

    // Последний день срока — целиком
    private function due($notice): Carbon
    {
        return Carbon::parse($notice->notified_at)->addDays((int) config('joining_contract.sign_days', 30))->endOfDay();
    }

    private function reminder(Carbon $due): ?int
    {
        if ($due->isPast()) {
            return 0;
        }

        $left = (int) now()->startOfDay()->diffInDays($due->copy()->startOfDay());

        return collect(self::REMINDERS)->filter(fn ($days) => $left <= $days)->min();
    }
}
