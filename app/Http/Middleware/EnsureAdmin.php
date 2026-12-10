<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Только администратор (super_admin или admin).
 * Проверка на сервере: скрытый пункт меню во фронтенде не защищает API.
 */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || !$user->hasRole(['super_admin', 'admin'])) {
            return response()->json(['message' => __('auth.forbidden')], 403);
        }

        return $next($request);
    }
}
