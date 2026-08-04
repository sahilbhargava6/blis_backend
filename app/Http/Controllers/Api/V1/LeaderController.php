<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Click;
use App\Models\Conversion;
use App\Models\Group;
use App\Models\TrackingLink;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LeaderController extends Controller
{
    /**
     * Distribute campaign to all members of the leader's group.
     * Automatically generates unique tracking links for each member.
     */
    public function distribute(Request $request, $id)
    {
        $campaign = Campaign::findOrFail($id);
        $leader = $request->user();

        // Find the group led by this leader
        $group = Group::where('leader_id', $leader->id)->first();

        if (!$group) {
            return response()->json(['message' => 'You do not have a group assigned as a leader.'], 404);
        }

        $members = $group->members;

        if ($members->isEmpty()) {
            return response()->json(['message' => 'No members found in your group to distribute to.'], 422);
        }

        $createdLinks = [];

        DB::transaction(function () use ($campaign, $members, &$createdLinks) {
            foreach ($members as $member) {
                // Ensure a tracking link doesn't already exist for this campaign & member
                $existingLink = TrackingLink::where('campaign_id', $campaign->id)
                    ->where('user_id', $member->id)
                    ->first();

                if (!$existingLink) {
                    $uniqueHash = Str::random(8) . '_' . $member->id;
                    $link = TrackingLink::create([
                        'campaign_id' => $campaign->id,
                        'user_id' => $member->id,
                        'unique_hash' => $uniqueHash,
                    ]);
                    $createdLinks[] = [
                        'member_id' => $member->id,
                        'member_name' => $member->name,
                        'unique_hash' => $uniqueHash,
                        'link' => url("/api/v1/track/click/{$uniqueHash}"),
                    ];
                }
            }
        });

        return response()->json([
            'message' => 'Campaign links successfully distributed to all group members.',
            'campaign_title' => $campaign->title,
            'distributed_links' => $createdLinks,
        ]);
    }

    /**
     * View stats for the leader's team.
     */
    public function teamStats(Request $request)
    {
        $leader = $request->user();
        $group = Group::where('leader_id', $leader->id)->first();

        if (!$group) {
            return response()->json(['message' => 'Group not found.'], 404);
        }

        $memberIds = $group->members()->pluck('id');

        $clicksCount = Click::whereIn('tracking_link_id', function ($query) use ($memberIds) {
            $query->select('id')->from('tracking_links')->whereIn('user_id', $memberIds);
        })->count();

        $conversionsCount = Conversion::whereIn('tracking_link_id', function ($query) use ($memberIds) {
            $query->select('id')->from('tracking_links')->whereIn('user_id', $memberIds);
        })->count();

        $membersList = User::whereIn('id', $memberIds)
            ->with(['wallet'])
            ->get()
            ->map(function ($member) {
                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'phone' => $member->phone,
                    'wallet' => [
                        'balance' => $member->wallet->balance ?? 0,
                        'pending_balance' => $member->wallet->pending_balance ?? 0
                    ]
                ];
            ]);

        return response()->json([
            'group_name' => $group->name,
            'stats' => [
                'total_members' => $memberIds->count(),
                'total_team_clicks' => $clicksCount,
                'total_team_conversions' => $conversionsCount,
            ],
            'members' => $membersList
        ]);
    }

    /**
     * View leader's own wallet earnings.
     */
    public function earnings(Request $request)
    {
        $leader = $request->user();
        $wallet = $leader->wallet;

        return response()->json([
            'earnings' => [
                'available_balance' => $wallet->balance ?? 0.00,
                'pending_balance' => $wallet->pending_balance ?? 0.00,
            ]
        ]);
    }
}
