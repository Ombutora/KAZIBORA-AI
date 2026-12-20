<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Lets a request through only when the signed-in user has an active subscription.
 * Runs after jwt.auth. Admins are exempt so they can support customers.
 * Answers 402 Payment Required with where to buy a plan.
 */
class EnsureActiveSubscription
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user && ($user->isAdmin() || $user->hasActiveSubscription())) {
            return $next($request);
        }

        return response()->json([
            'error' => 'An active subscription is required. Choose a plan to continue.',
            'plans_url' => url('/api/payments/plans'),
        ], 402);
    }
}
