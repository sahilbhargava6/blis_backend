<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Group;
use App\Models\TrackingLink;
use App\Models\User;
use App\Models\Wallet;
use App\Services\CommissionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class BlisPlatformTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test the WhatsApp/SMS OTP authentication send action.
     */
    public function test_otp_can_be_sent(): void
    {
        $response = $this->postJson('/api/v1/auth/otp/send', [
            'phone' => '+1234567890',
        ]);

        $response->assertStatus(200)
                 ->assertJsonStructure(['message', 'phone', 'otp_preview']);
                 
        $this->assertTrue(Cache::has('otp_+1234567890'));
    }

    /**
     * Test verifying OTP and obtaining Sanctum token.
     */
    public function test_otp_verification_creates_user_and_wallet(): void
    {
        // 1. Send OTP first
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '+1234567890']);
        $otp = Cache::get('otp_+1234567890');

        // 2. Verify OTP
        $response = $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '+1234567890',
            'otp' => (string) $otp,
            'name' => 'John Member',
            'role' => 'member',
        ]);

        $response->assertStatus(200)
                 ->assertJsonStructure(['token', 'user']);

        // Assert user and wallet exist in DB
        $user = User::where('phone', '+1234567890')->first();
        $this->assertNotNull($user);
        $this->assertEquals('John Member', $user->name);
        $this->assertEquals('member', $user->role);
        
        $wallet = Wallet::where('user_id', $user->id)->first();
        $this->assertNotNull($wallet);
        $this->assertEquals(0.00, $wallet->balance);
    }

    /**
     * Test CheckRole middleware forbids unauthorized actions.
     */
    public function test_role_middleware_forbids_invalid_role(): void
    {
        $member = User::factory()->create(['role' => 'member']);
        $token = $member->createToken('test_token')->plainTextToken;

        // Try to access admin stats as a member
        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}"
        ])->getJson('/api/v1/admin/stats');

        $response->assertStatus(403);
    }

    /**
     * Test the 20-member group enrollment limit.
     */
    public function test_group_cannot_exceed_20_members(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $token = $admin->createToken('admin_token')->plainTextToken;

        $leader = User::factory()->create(['role' => 'leader']);
        $group = Group::create([
            'name' => 'Beta Team',
            'leader_id' => $leader->id,
        ]);

        // Create 20 existing members in the group
        User::factory()->count(20)->create([
            'role' => 'member',
            'group_id' => $group->id,
        ]);

        // Try to assign a 21st member
        $newMember = User::factory()->create(['role' => 'member']);

        $response = $this->withHeaders([
            'Authorization' => "Bearer {$token}"
        ])->postJson('/api/v1/admin/users/assign-group', [
            'user_id' => $newMember->id,
            'group_id' => $group->id,
        ]);

        // Assert code 420 or 422 returned for limit violation
        $response->assertStatus(420);
        $this->assertNull($newMember->fresh()->group_id);
    }

    /**
     * Test click tracking redirection and sub_id query parameter attachment.
     */
    public function test_click_tracking_redirection_flow(): void
    {
        $member = User::factory()->create(['role' => 'member']);
        $campaign = Campaign::create([
            'title' => 'Sample Campaign',
            'master_affiliate_link' => 'https://brand.com/offer',
            'commission_type' => 'CPA',
            'total_payout' => 100.00,
        ]);

        $trackingLink = TrackingLink::create([
            'campaign_id' => $campaign->id,
            'user_id' => $member->id,
            'unique_hash' => 'hash123',
        ]);

        $response = $this->get('/api/v1/track/click/hash123');

        // Should return a 302 redirect
        $response->assertStatus(302);
        
        // Target URL must include the sub_id query param
        $location = $response->headers->get('Location');
        $this->assertStringContainsString('sub_id=', $location);
    }

    /**
     * Test the 3-way commission split logic.
     */
    public function test_three_way_commission_split(): void
    {
        // 1. Setup Admin, Leader, Member
        $admin = User::factory()->create(['role' => 'admin']);
        Wallet::create(['user_id' => $admin->id, 'balance' => 0.00, 'pending_balance' => 0.00]);

        $leader = User::factory()->create(['role' => 'leader']);
        Wallet::create(['user_id' => $leader->id, 'balance' => 0.00, 'pending_balance' => 0.00]);

        $group = Group::create([
            'name' => 'Gold Team',
            'leader_id' => $leader->id,
        ]);

        $member = User::factory()->create(['role' => 'member', 'group_id' => $group->id]);
        Wallet::create(['user_id' => $member->id, 'balance' => 0.00, 'pending_balance' => 0.00]);

        // 2. Setup Campaign and Link
        $campaign = Campaign::create([
            'title' => 'Split Campaign',
            'master_affiliate_link' => 'https://brand.com/offer',
            'commission_type' => 'CPA',
            'total_payout' => 100.00,
        ]);

        $trackingLink = TrackingLink::create([
            'campaign_id' => $campaign->id,
            'user_id' => $member->id,
            'unique_hash' => 'split_hash',
        ]);

        // 3. Process the split using the service
        $commissionService = new CommissionService();
        $conversion = $commissionService->processConversionSplit($trackingLink, 100.00, '127.0.0.1', 'click_123');

        // 4. Verify Wallet balances (Member: 70%, Leader: 20%, Admin: 10%)
        $this->assertEquals(70.00, $member->wallet->fresh()->pending_balance);
        $this->assertEquals(20.00, $leader->wallet->fresh()->pending_balance);
        $this->assertEquals(10.00, $admin->wallet->fresh()->pending_balance);

        // Verify conversion holds pending status
        $this->assertEquals('pending', $conversion->status);
        $this->assertNotNull($conversion->holding_ends_at);
    }

    /**
     * Test ClickVelocityMiddleware blocks fraud click attempts.
     */
    public function test_click_velocity_throttles_fraudulent_clicks(): void
    {
        $ip = '192.168.1.50';
        $minuteKey = 'click_count_' . $ip . '_' . date('YmdHi');
        
        // Simulate 50 clicks already made by this IP
        Cache::put($minuteKey, 50, 120);

        // Attempt 51st click
        $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
                         ->get('/api/v1/track/click/dummyhash');

        // Should return 429 Too Many Requests
        $response->assertStatus(429);
        $this->assertTrue(Cache::has('blocked_ip_' . $ip));
    }
}
