<?php

namespace App\Providers;

use App\Services\EmailNotifier;
use App\Services\ErrorAlerts;
use App\Services\RealtimeNotifier;
use App\Services\TelegramNotifier;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        $this->app->singleton(ErrorAlerts::class);
        $this->app->singleton(TelegramNotifier::class);
        $this->app->singleton(RealtimeNotifier::class);
        $this->app->singleton(EmailNotifier::class);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Сообщения о сбоях уходят, когда ответ уже отправлен пользователю
        $this->app->terminating(function () {
            $this->app->make(ErrorAlerts::class)->flush();
        });

        // Уведомления в Telegram — тоже после ответа: подписание не ждёт Telegram
        $this->app->terminating(function () {
            $this->app->make(TelegramNotifier::class)->flush();
        });

        // Сигнал колокольчику через Reverb — после ответа
        $this->app->terminating(function () {
            $this->app->make(EmailNotifier::class)->flush();
        });

        $this->app->terminating(function () {
            $this->app->make(RealtimeNotifier::class)->flush();
        });
    }
}
