<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Главный администратор (super_admin) и владелец: отчёты, заказы подписей с тарифами, заявки медиаторов.
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if (!$user || !$user->hasRole('super_admin')) {
            return response()->json(['message' => __('auth.forbidden')], 403);
        }

        return $next($request);
    }
}
