<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Click;
use App\Models\Conversion;
use App\Models\TrackingLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class MemberController extends Controller
{
    /**
     * Generate a unique tracking link for a campaign.
     */
    public function generateLink(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'campaign_id' => 'required|exists:campaigns,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = $request->user();
        $campaignId = $request->input('campaign_id');

        // Check if link already exists
        $trackingLink = TrackingLink::where('campaign_id', $campaignId)
            ->where('user_id', $user->id)
            ->first();

        if (!$trackingLink) {
            $uniqueHash = Str::random(8) . '_' . $user->id;
            $trackingLink = TrackingLink::create([
                'campaign_id' => $campaignId,
                'user_id' => $user->id,
                'unique_hash' => $uniqueHash,
            ]);
        }

        return response()->json([
            'message' => 'Tracking link generated successfully.',
            'unique_hash' => $trackingLink->unique_hash,
            'tracking_url' => url("/api/v1/track/click/{$trackingLink->unique_hash}"),
        ], 201);
    }

    /**
     * Browse active campaigns.
     */
    public function browseCampaigns()
    {
        $campaigns = Campaign::all();

        return response()->json([
            'campaigns' => $campaigns
        ]);
    }

    /**
     * View stats and earnings.
     */
    public function stats(Request $request)
    {
        $user = $request->user();
        $wallet = $user->wallet;

        $trackingLinkIds = TrackingLink::where('user_id', $user->id)->pluck('id');

        $clicksCount = Click::whereIn('tracking_link_id', $trackingLinkIds)->count();
        $conversionsCount = Conversion::whereIn('tracking_link_id', $trackingLinkIds)->count();

        return response()->json([
            'stats' => [
                'clicks' => $clicksCount,
                'conversions' => $conversionsCount,
                'balance' => $wallet->balance ?? 0.00,
                'pending_balance' => $wallet->pending_balance ?? 0.00,
            ]
        ]);
    }
}
