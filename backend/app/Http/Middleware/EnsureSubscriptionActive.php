<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * An organization whose trial or paid plan has ended is read-only until it
 * pays: every change answers 402 with code subscription_expired. Reading
 * stays open, and so do paying (billing), support chat, marking
 * notifications read and registering a phone — nothing is deleted.
 */
class EnsureSubscriptionActive
{
    /** Changes still allowed while expired (paths under api/v1/). */
    private const ALWAYS_OPEN = ['billing/*', 'support/*', 'notifications/*', 'users/me/fcm-token'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || ! $request->user()->organization?->isReadOnly()) {
            return $next($request);
        }

        foreach (self::ALWAYS_OPEN as $path) {
            if ($request->is("api/v1/{$path}")) {
                return $next($request);
            }
        }

        return response()->json([
            'message' => 'Your organization’s trial or plan has ended, so it’s read-only for now. An admin can renew it on the Billing page; nothing has been deleted.',
            'code' => 'subscription_expired',
        ], 402);
    }
}
