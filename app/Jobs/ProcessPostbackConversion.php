<?php

namespace App\Jobs;

use App\Models\TrackingLink;
use App\Services\CommissionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessPostbackConversion implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected $trackingLinkId;
    protected $amount;
    protected $ip;
    protected $clickId;

    /**
     * Create a new job instance.
     */
    public function __construct(int $trackingLinkId, float $amount, string $ip, string $clickId)
    {
        $this->trackingLinkId = $trackingLinkId;
        $this->amount = $amount;
        $this->ip = $ip;
        $this->clickId = $clickId;
    }

    /**
     * Execute the job.
     */
    public function handle(CommissionService $commissionService): void
    {
        $trackingLink = TrackingLink::with('user.group.leader')->find($this->trackingLinkId);

        if (!$trackingLink) {
            Log::error("ProcessPostbackConversion: TrackingLink ID {$this->trackingLinkId} not found.");
            return;
        }

        try {
            $commissionService->processConversionSplit(
                $trackingLink,
                $this->amount,
                $this->ip,
                $this->clickId
            );
            Log::info("ProcessPostbackConversion: Successfully processed split for Click ID: {$this->clickId}");
        } catch (\Exception $e) {
            Log::error("ProcessPostbackConversion: Failed to process split for Click ID: {$this->clickId}. Error: " . $e->getMessage());
            throw $e;
        }
    }
}
