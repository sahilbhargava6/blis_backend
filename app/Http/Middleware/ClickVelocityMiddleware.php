<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Cache;

class ClickVelocityMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $ip = $request->ip();

        // 1. Check if IP is already temporarily blocked
        if (Cache::has('blocked_ip_' . $ip)) {
            return response()->json([
                'message' => 'Too many requests. Your IP has been temporarily blocked due to unusual click activity.'
            ], 429);
        }

        $minuteKey = 'click_count_' . $ip . '_' . date('YmdHi');

        // 2. Retrieve current minute count
        $count = (int) Cache::get($minuteKey, 0);
        $count++;

        // Save back with a short expiry (2 minutes is safe to cover the current minute rollover)
        Cache::put($minuteKey, $count, 120);

        // 3. If clicks exceed 50 per minute, block the IP for 10 minutes
        if ($count > 50) {
            Cache::put('blocked_ip_' . $ip, true, now()->addMinutes(10));
            return response()->json([
                'message' => 'Too many requests. Your IP has been temporarily blocked due to unusual click activity.'
            ], 429);
        }

        return $next($request);
    }
}
