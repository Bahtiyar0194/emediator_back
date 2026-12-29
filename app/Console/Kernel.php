<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     *
     * @param  \Illuminate\Console\Scheduling\Schedule  $schedule
     * @return void
     */
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command('inspire')->hourly();

        // Истёкшие токены входа (sanctum.expiration) — удаляем раз в сутки
        $schedule->command('sanctum:prune-expired --hours=24')->daily();

        // Напоминание медиатору: документ ждёт его подписи больше суток
        $schedule->command('notifications:mediator-reminders')->hourly()->withoutOverlapping();

        // Договор присоединения: уведомления действующим медиаторам и напоминания о сроке
        $schedule->command('joining-contract:notify')->hourly()->withoutOverlapping();

        // Каталог: приглашение тем, у кого всё готово, кроме согласия
        $schedule->command('catalog:invite')->hourly()->withoutOverlapping();

        // Сайт, API и диск в порядке — отметка на healthchecks.io (scripts/MONITORING.md)
        $schedule->command('monitor:site')->everyFiveMinutes()->withoutOverlapping(10)
            ->when(function () {
                return (bool) config('monitoring.ping_url');
            });

        // Попытки входа и подписи через QR (temp_sign_tokens) действуют 15 минут — старше суток не нужны
        $schedule->call(function () {
            \App\Models\TempSignToken::where('created_at', '<', now()->subDay())->delete();
        })->daily();

        // Уведомления в кабинете старше 90 дней не нужны
        $schedule->call(function () {
            app(\App\Services\UserNotifier::class)->prune();
        })->daily();
    }

    /**
     * Register the commands for the application.
     *
     * @return void
     */
    protected function commands()
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
