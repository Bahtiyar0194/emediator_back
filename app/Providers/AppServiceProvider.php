<?php

namespace App\Providers;

use App\Services\ErrorAlerts;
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
    }
}
