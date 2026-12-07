<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ChapterMember;
use App\Models\ChapterReferral;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChapterActivityTest extends TestCase
{
    use RefreshDatabase;

    private Chapter $chapter;
    private ChapterMember $asha;
    private ChapterMember $ravi;
    private ChapterMember $meera;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chapter = Chapter::create(['name' => 'Andheri Chapter', 'city' => 'Mumbai']);
        $make = fn ($name, $phone) => $this->chapter->members()->create([
            'name' => $name, 'phone' => $phone, 'age' => 30, 'business_name' => "$name Co", 'business_type' => 'Other',
        ]);
        $this->asha = $make('Asha', '+919876543210');
        $this->ravi = $make('Ravi', '+919800000001');
        $this->meera = $make('Meera', '+919800000002');
    }

    private function headers(string $role = 'admin', ?string $phone = null): array
    {
        $phone ??= '+9100000' . random_int(10000, 99999);
        $user = User::factory()->create(['role' => $role, 'phone' => $phone]);

        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken];
    }

    /**
     * Tests switch between people, so forget whoever the previous request signed in as.
     */
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $this->app['auth']->forgetGuards();

        return parent::json($method, $uri, $data, $headers, $options);
    }

    private function rollCall(array $statuses, string $date = '2026-12-01'): array
    {
        return [
            'held_on' => $date,
            'attendance' => collect($statuses)->map(fn ($status, $id) => ['member_id' => $id, 'status' => $status])->values()->all(),
        ];
    }

    public function test_activity_endpoints_are_admin_only(): void
    {
        $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity")->assertStatus(401);
        $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity", $this->headers('member'))->assertStatus(403);
        $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity", $this->headers())->assertOk();
    }

    public function test_recording_a_meeting_and_attendance_rate(): void
    {
        $h = $this->headers();
        $url = "/api/v1/admin/chapters/{$this->chapter->id}/meetings";

        $this->postJson($url, $this->rollCall([$this->asha->id => 'present', $this->ravi->id => 'absent', $this->meera->id => 'substitute'], '2026-12-01'), $h)->assertCreated();
        $this->postJson($url, $this->rollCall([$this->asha->id => 'late', $this->ravi->id => 'absent', $this->meera->id => 'present'], '2026-11-24'), $h)->assertCreated();

        $data = $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity", $h)->assertOk()->json();

        $this->assertSame(2, $data['totals']['meetings']);
        // 6 marks, 2 absences -> 67%
        $this->assertEquals(67, $data['totals']['attendance_rate']);
        $ravi = collect($data['members'])->firstWhere('id', $this->ravi->id);
        $this->assertSame(2, $ravi['stats']['attendance']['absent']);
        $this->assertEquals(0, $ravi['stats']['attendance']['rate']);
        $asha = collect($data['members'])->firstWhere('id', $this->asha->id);
        $this->assertEquals(100, $asha['stats']['attendance']['rate']);
        $this->assertSame('2026-12-01', $data['meetings'][0]['held_on']);
    }

    public function test_saving_the_same_date_again_replaces_the_roll_call(): void
    {
        $h = $this->headers();
        $url = "/api/v1/admin/chapters/{$this->chapter->id}/meetings";

        $this->postJson($url, $this->rollCall([$this->asha->id => 'absent', $this->ravi->id => 'absent']), $h)->assertCreated();
        $this->postJson($url, $this->rollCall([$this->asha->id => 'present']), $h)->assertOk()->assertJson(['message' => 'Meeting updated.']);

        $data = $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity", $h)->json();
        $this->assertSame(1, $data['totals']['meetings']);
        $this->assertEquals(100, $data['totals']['attendance_rate']);
    }

    public function test_meeting_rejects_future_dates_and_outsiders(): void
    {
        $h = $this->headers();
        $url = "/api/v1/admin/chapters/{$this->chapter->id}/meetings";
        $other = Chapter::create(['name' => 'Other', 'city' => 'Pune']);
        $outsider = $other->members()->create(['name' => 'X', 'phone' => '+911', 'age' => 30, 'business_name' => 'X', 'business_type' => 'Other']);

        $this->postJson($url, $this->rollCall([$this->asha->id => 'present'], now()->addDays(2)->toDateString()), $h)
            ->assertStatus(422)->assertJsonValidationErrors('held_on');
        $this->postJson($url, $this->rollCall([$outsider->id => 'present']), $h)
            ->assertStatus(422)->assertJsonValidationErrors('attendance.0.member_id');
        $this->postJson($url, $this->rollCall([$this->asha->id => 'asleep']), $h)
            ->assertStatus(422)->assertJsonValidationErrors('attendance.0.status');
    }

    public function test_admin_logs_and_closes_a_referral(): void
    {
        $h = $this->headers();
        $base = "/api/v1/admin/chapters/{$this->chapter->id}/referrals";

        $this->postJson($base, ['from_member_id' => $this->asha->id, 'to_member_id' => $this->asha->id, 'contact_name' => 'Self'], $h)
            ->assertStatus(422)->assertJsonValidationErrors('to_member_id');

        $id = $this->postJson($base, [
            'from_member_id' => $this->asha->id, 'to_member_id' => $this->ravi->id, 'contact_name' => 'Mr Shah', 'details' => 'Needs a website',
        ], $h)->assertCreated()->json('referral.id');

        $this->patchJson("$base/$id", ['status' => 'won'], $h)->assertStatus(422)->assertJsonValidationErrors('business_value');
        $this->patchJson("$base/$id", ['status' => 'won', 'business_value' => 45000], $h)->assertOk()
            ->assertJsonPath('referral.status', 'won');

        $data = $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity", $h)->json();
        $this->assertEquals(45000, $data['totals']['business_value']);
        $asha = collect($data['members'])->firstWhere('id', $this->asha->id);
        $ravi = collect($data['members'])->firstWhere('id', $this->ravi->id);
        $this->assertSame(1, $asha['stats']['referrals_given']);
        $this->assertEquals(45000, $asha['stats']['business_generated']);
        $this->assertEquals(45000, $ravi['stats']['business_won']);

        // Reopening clears the value
        $this->patchJson("$base/$id", ['status' => 'open'], $h)->assertOk()->assertJsonPath('referral.business_value', null);
    }

    public function test_member_sees_their_chapter_by_phone(): void
    {
        $data = $this->getJson('/api/v1/my/chapters', $this->headers('member', '+919876543210'))->assertOk()->json('chapters');

        $this->assertCount(1, $data);
        $this->assertSame($this->asha->id, $data[0]['me']['id']);
        $this->assertCount(2, $data[0]['members']); // everyone but me

        $this->getJson('/api/v1/my/chapters', $this->headers('member', '+910000000099'))->assertOk()->assertJsonCount(0, 'chapters');
    }

    public function test_member_gives_referral_and_only_receiver_can_close_it(): void
    {
        $asha = $this->headers('member', '+919876543210');
        $ravi = $this->headers('member', '+919800000001');

        $id = $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/referrals", [
            'to_member_id' => $this->ravi->id, 'contact_name' => 'Mrs Rao', 'contact_phone' => '+919811111111',
        ], $asha)->assertCreated()->json('referral.id');

        $this->assertSame($this->asha->id, ChapterReferral::find($id)->from_member_id);

        // The giver cannot mark it won; the receiver can.
        $this->patchJson("/api/v1/my/referrals/$id", ['status' => 'won', 'business_value' => 1000], $asha)->assertStatus(403);
        $this->patchJson("/api/v1/my/referrals/$id", ['status' => 'won', 'business_value' => 1000], $ravi)->assertOk();

        $mine = $this->getJson('/api/v1/my/chapters', $asha)->json('chapters.0');
        $this->assertEquals(1000, $mine['stats']['business_generated']);
        $this->assertCount(1, $mine['referrals']);
    }

    public function test_member_cannot_refer_outside_their_chapter(): void
    {
        $asha = $this->headers('member', '+919876543210');
        $other = Chapter::create(['name' => 'Other', 'city' => 'Pune']);
        $outsider = $other->members()->create(['name' => 'X', 'phone' => '+911', 'age' => 30, 'business_name' => 'X', 'business_type' => 'Other']);

        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/referrals", ['to_member_id' => $outsider->id, 'contact_name' => 'A'], $asha)
            ->assertStatus(422)->assertJsonValidationErrors('to_member_id');
        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/referrals", ['to_member_id' => $this->asha->id, 'contact_name' => 'A'], $asha)
            ->assertStatus(422)->assertJsonValidationErrors('to_member_id');
        // Not a member of the other chapter at all
        $this->postJson("/api/v1/my/chapters/{$other->id}/referrals", ['to_member_id' => $outsider->id, 'contact_name' => 'A'], $asha)
            ->assertStatus(403);
    }
}
