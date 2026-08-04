<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\TrackingLink;
use App\Jobs\ProcessPostbackConversion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ClickTrackingController extends Controller
{
    /**
     * Public Redirection Flow for tracking links.
     * Logs click to Redis and redirects user to master affiliate link.
     */
    public function trackClick(Request $request, $hash)
    {
        $trackingLink = Cache::remember("link_cache_{$hash}", 86400, function () use ($hash) {
            return TrackingLink::with('campaign')->where('unique_hash', $hash)->first();
        });

        if (!$trackingLink) {
            return response()->json(['message' => 'Invalid tracking link.'], 404);
        }

        $campaign = $trackingLink->campaign;
        $ip = $request->ip();
        $clickId = (string) Str::uuid();

        // 1. Log click details to a temporary Redis mapping to associate sub_id back on S2S webhook
        $clickData = [
            'tracking_link_id' => $trackingLink->id,
            'ip_address' => $ip,
            'clicked_at' => now()->toDateTimeString(),
        ];

        try {
            // Store mapping for S2S webhook lookup (expires in 30 days)
            Cache::put('click_ref_' . $clickId, $clickData, now()->addDays(30));

            // Push click into a Redis queue list for batch insertion job
            // Using Cache store if Redis facade is not configured, or direct Redis RPUSH
            if ((config('database.redis.client') === 'phpredis' || class_exists('Illuminate\Support\Facades\Redis')) && extension_loaded('redis')) {
                Redis::rpush('clicks_queue', json_encode($clickData));
            } else {
                // Fallback queue using cache
                $queue = Cache::get('clicks_queue_fallback', []);
                $queue[] = $clickData;
                Cache::put('clicks_queue_fallback', $queue);
            }
        } catch (\Throwable $e) {
            Log::error('Redis click log failed: ' . $e->getMessage());
            // Fail-safe direct database write if Redis goes down in dev
            try {
                $trackingLink->clicks()->create([
                    'ip_address' => $ip,
                    'clicked_at' => now(),
                ]);
            } catch (\Throwable $dbEx) {
                Log::error('Fallback DB click log failed: ' . $dbEx->getMessage());
            }
        }

        // 2. Attach click_id as sub_id tracking query parameter to master affiliate link
        $separator = strpos($campaign->master_affiliate_link, '?') === false ? '?' : '&';
        $redirectUrl = $campaign->master_affiliate_link . $separator . 'sub_id=' . $clickId;

        // 3. Redirect user
        return redirect()->away($redirectUrl);
    }

    /**
     * Server-to-Server (S2S) Webhook listener.
     */
    public function postback(Request $request)
    {
        $subId = $request->input('sub_id');
        $amount = (float) $request->input('amount', 0.00);

        if (empty($subId)) {
            return response()->json(['message' => 'Missing sub_id parameters.'], 400);
        }

        // Retrieve original click mapping from cache
        $clickData = Cache::get('click_ref_' . $subId);

        if (!$clickData) {
            // Log warning: conversion came but no matching click found (possibly expired or external test)
            Log::warning("S2S Postback received with unmatched sub_id: {$subId}");
            return response()->json(['message' => 'Invalid or expired sub_id.'], 404);
        }

        $trackingLinkId = $clickData['tracking_link_id'];
        $ip = $clickData['ip_address'];

        // Dispatch conversion processing to Laravel queues
        ProcessPostbackConversion::dispatch($trackingLinkId, $amount, $ip, $subId);

        return response()->json([
            'message' => 'Postback received. Processing conversion split queue.',
            'status' => 'queued'
        ]);
    }
}
