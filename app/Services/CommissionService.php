<?php

namespace App\Services;

use App\Models\Conversion;
use App\Models\User;
use App\Models\Wallet;
use App\Models\TrackingLink;
use Illuminate\Support\Facades\DB;

class CommissionService
{
    /**
     * Process S2S conversion postback and split the commission 3 ways.
     */
    public function processConversionSplit(TrackingLink $trackingLink, float $totalAmount, string $clickIp, string $clickId)
    {
        return DB::transaction(function () use ($trackingLink, $totalAmount, $clickIp, $clickId) {
            // 1. Calculate split percentages (e.g. 70% Member, 20% Leader, 10% Admin)
            $memberShare = $totalAmount * 0.70;
            $leaderShare = $totalAmount * 0.20;
            $adminShare = $totalAmount * 0.10;

            // 2. Identify the entities
            $member = $trackingLink->user;
            
            // Member's group leader
            $leader = null;
            if ($member->group_id && $member->group) {
                $leader = $member->group->leader;
            }

            // Find an admin user to receive master wallet funds (or first admin, fallback to first user)
            $admin = User::where('role', 'admin')->first() ?: User::first();

            // Set holding period of 30 days (prevention of chargebacks)
            $holdingDays = 30;
            $holdingEndsAt = now()->addDays($holdingDays);

            // 3. Create the conversion record
            $conversion = Conversion::create([
                'tracking_link_id' => $trackingLink->id,
                'amount' => $totalAmount,
                'status' => 'pending',
                'click_ip' => $clickIp,
                'click_id' => $clickId,
                'holding_ends_at' => $holdingEndsAt,
            ]);

            // 4. Update pending balances in wallets
            // Member wallet
            $this->creditPendingWallet($member, $memberShare);

            // Leader wallet
            if ($leader) {
                $this->creditPendingWallet($leader, $leaderShare);
            } else {
                // If no leader, add the leader share to admin/platform
                $adminShare += $leaderShare;
            }

            // Admin/Platform wallet
            if ($admin) {
                $this->creditPendingWallet($admin, $adminShare);
            }

            return $conversion;
        });
    }

    /**
     * Credit pending balance to user's wallet.
     */
    protected function creditPendingWallet(User $user, float $amount)
    {
        $wallet = Wallet::firstOrCreate(
            ['user_id' => $user->id],
            ['balance' => 0.00, 'pending_balance' => 0.00]
        );

        $wallet->increment('pending_balance', $amount);
    }
}
