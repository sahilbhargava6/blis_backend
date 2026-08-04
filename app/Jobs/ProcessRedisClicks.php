<?php

namespace App\Jobs;

use App\Models\Click;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

class ProcessRedisClicks implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Create a new job instance.
     */
    public function __construct()
    {
        //
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $clicksToInsert = [];
        $batchSize = 500;

        try {
            // Check if Redis client is configured and extension is available
            if ((config('database.redis.client') === 'phpredis' || class_exists('Illuminate\Support\Facades\Redis')) && extension_loaded('redis')) {
                // Consume from Redis list
                while (count($clicksToInsert) < $batchSize) {
                    $clickJson = Redis::lpop('clicks_queue');
                    if (!$clickJson) {
                        break;
                    }
                    $clickData = json_decode($clickJson, true);
                    if ($clickData) {
                        $clicksToInsert[] = [
                            'tracking_link_id' => $clickData['tracking_link_id'],
                            'ip_address' => $clickData['ip_address'],
                            'clicked_at' => $clickData['clicked_at'],
                        ];
                    }
                }
            } else {
                // Fallback Cache list queue consumption
                $queue = Cache::get('clicks_queue_fallback', []);
                if (!empty($queue)) {
                    $chunk = array_slice($queue, 0, $batchSize);
                    // Update fallback queue
                    Cache::put('clicks_queue_fallback', array_slice($queue, $batchSize));
                    
                    foreach ($chunk as $clickData) {
                        $clicksToInsert[] = [
                            'tracking_link_id' => $clickData['tracking_link_id'],
                            'ip_address' => $clickData['ip_address'],
                            'clicked_at' => $clickData['clicked_at'],
                        ];
                    }
                }
            }

            // Perform batch insert to PostgreSQL
            if (!empty($clicksToInsert)) {
                Click::insert($clicksToInsert);
                $count = count($clicksToInsert);
                Log::info("ProcessRedisClicks: Successfully batch-inserted {$count} clicks from Redis into database.");
            }
        } catch (\Throwable $e) {
            Log::error("ProcessRedisClicks: Click batch-ingest failed. Error: " . $e->getMessage());
        }
    }
}
