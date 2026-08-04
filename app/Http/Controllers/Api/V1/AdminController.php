<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\Click;
use App\Models\Conversion;
use App\Models\Group;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AdminController extends Controller
{
    /**
     * View global platform statistics.
     */
    public function stats()
    {
        $totalUsers = User::count();
        $totalLeaders = User::where('role', 'leader')->count();
        $totalMembers = User::where('role', 'member')->count();
        
        $totalClicks = Click::count();
        $totalConversions = Conversion::count();
        
        $earnings = DB::table('conversions')
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN amount ELSE 0 END) as approved_amount")
            ->selectRaw("SUM(CASE WHEN status = 'pending' THEN amount ELSE 0 END) as pending_amount")
            ->first();

        return response()->json([
            'stats' => [
                'users' => $totalUsers,
                'leaders' => $totalLeaders,
                'members' => $totalMembers,
                'clicks' => $totalClicks,
                'conversions' => $totalConversions,
                'approved_payouts' => $earnings->approved_amount ?? 0,
                'pending_payouts' => $earnings->pending_amount ?? 0,
            ]
        ]);
    }

    /**
     * Create a new campaign.
     */
    public function storeCampaign(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'master_affiliate_link' => 'required|url',
            'commission_type' => 'required|in:CPA,CPS,Revenue Share',
            'total_payout' => 'required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $campaign = Campaign::create($request->all());

        return response()->json([
            'message' => 'Campaign created successfully.',
            'campaign' => $campaign
        ], 201);
    }

    /**
     * Edit an existing campaign.
     */
    public function updateCampaign(Request $request, $id)
    {
        $campaign = Campaign::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'master_affiliate_link' => 'sometimes|required|url',
            'commission_type' => 'sometimes|required|in:CPA,CPS,Revenue Share',
            'total_payout' => 'sometimes|required|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $campaign->update($request->all());

        return response()->json([
            'message' => 'Campaign updated successfully.',
            'campaign' => $campaign
        ]);
    }

    /**
     * Assign a user (member) to a group, enforcing the 20-member limit.
     */
    public function assignGroup(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required|exists:users,id',
            'group_id' => 'required|exists:groups,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $user = User::findOrFail($request->user_id);
        $group = Group::findOrFail($request->group_id);

        if ($user->role !== 'member') {
            return response()->json(['message' => 'Only users with the member role can be assigned to groups.'], 422);
        }

        // Enforce the 20-member cap
        $currentCount = $group->members()->count();
        if ($currentCount >= 20) {
            return response()->json([
                'message' => 'Group enrollment limit exceeded. Groups cannot have more than 20 members.'
            ], 420);
        }

        $user->group_id = $group->id;
        $user->save();

        return response()->json([
            'message' => 'User assigned to group successfully.',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'group_id' => $user->group_id
            ]
        ]);
    }

    /**
     * Bulk payout approval for users.
     */
    public function approveBulkPayouts(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $userIds = $request->input('user_ids');

        // Approve and release pending funds for selected users
        $updatedCount = DB::transaction(function () use ($userIds) {
            $wallets = Wallet::whereIn('user_id', $userIds)->get();
            $count = 0;

            foreach ($wallets as $wallet) {
                if ($wallet->pending_balance > 0) {
                    $wallet->balance += $wallet->pending_balance;
                    $wallet->pending_balance = 0.00;
                    $wallet->save();
                    $count++;
                }
            }

            return $count;
        });

        return response()->json([
            'message' => "Bulk payouts completed. Released pending balances for {$updatedCount} wallets."
        ]);
    }
}
