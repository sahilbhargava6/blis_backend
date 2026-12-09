<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ChapterMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ChapterLeadershipTest extends TestCase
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
        $this->asha = $this->seat($this->chapter, 'Asha', '+919876543210');
        $this->ravi = $this->seat($this->chapter, 'Ravi', '+919800000001');
        $this->meera = $this->seat($this->chapter, 'Meera', '+919800000002');
    }

    private function seat(Chapter $chapter, string $name, string $phone): ChapterMember
    {
        return $chapter->members()->create([
            'name' => $name, 'phone' => $phone, 'age' => 30, 'business_name' => "$name Co", 'business_type' => 'Other',
        ]);
    }

    private function headers(string $role = 'admin', ?string $phone = null): array
    {
        $phone ??= '+9100000' . random_int(10000, 99999);
        $user = User::where('phone', $phone)->first() ?? User::factory()->create(['role' => $role, 'phone' => $phone]);

        return ['Authorization' => 'Bearer ' . $user->createToken('t')->plainTextToken];
    }

    /** Tests switch between people, so forget whoever the previous request signed in as. */
    public function json($method, $uri, array $data = [], array $headers = [], $options = 0)
    {
        $this->app['auth']->forgetGuards();

        return parent::json($method, $uri, $data, $headers, $options);
    }

    private function assign(ChapterMember $member, ?string $role)
    {
        return $this->patchJson("/api/v1/admin/chapters/{$this->chapter->id}/members/{$member->id}/leadership", ['role' => $role], $this->headers());
    }

    private function rollCall(): array
    {
        return [
            'held_on' => '2026-12-01',
            'attendance' => [
                ['member_id' => $this->asha->id, 'status' => 'present'],
                ['member_id' => $this->ravi->id, 'status' => 'absent'],
            ],
        ];
    }

    public function test_only_admins_assign_roles(): void
    {
        $url = "/api/v1/admin/chapters/{$this->chapter->id}/members/{$this->asha->id}/leadership";
        $this->patchJson($url, ['role' => 'secretary'], $this->headers('member', '+919876543210'))->assertStatus(403);
        $this->assign($this->asha, 'treasurer')->assertStatus(422);
        $this->assign($this->asha, 'secretary')->assertOk()->assertJson(['message' => 'Asha is now Secretary/Treasurer.']);

        $this->assertSame('secretary', $this->asha->fresh()->leadership_role);
    }

    public function test_giving_a_role_to_someone_else_moves_it(): void
    {
        $this->assign($this->asha, 'secretary')->assertOk();
        $this->assign($this->ravi, 'secretary')->assertOk()->assertJson(['message' => 'Ravi is now Secretary/Treasurer (taking over from Asha).']);

        $this->assertNull($this->asha->fresh()->leadership_role);
        $this->assertSame('secretary', $this->ravi->fresh()->leadership_role);

        $this->assign($this->ravi, null)->assertOk();
        $this->assertNull($this->ravi->fresh()->leadership_role);
    }

    public function test_cannot_assign_a_member_of_another_chapter(): void
    {
        $other = Chapter::create(['name' => 'Kothrud Chapter', 'city' => 'Pune']);
        $outsider = $this->seat($other, 'Om', '+919811111111');

        $this->patchJson("/api/v1/admin/chapters/{$this->chapter->id}/members/{$outsider->id}/leadership", ['role' => 'president'], $this->headers())
            ->assertNotFound();
    }

    public function test_secretary_records_attendance_for_their_chapter(): void
    {
        $this->assign($this->asha, 'secretary');
        $secretary = $this->headers('member', '+919876543210');

        $data = $this->getJson("/api/v1/my/chapters/{$this->chapter->id}/manage", $secretary)->assertOk()->json();
        $this->assertSame('secretary', $data['my_role']);
        $this->assertCount(3, $data['members']);
        $this->assertArrayNotHasKey('referrals', $data);

        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/meetings", $this->rollCall(), $secretary)->assertCreated();
        $meetingId = $this->chapter->meetings()->value('id');

        $this->getJson("/api/v1/my/chapters/{$this->chapter->id}/meetings/{$meetingId}", $secretary)
            ->assertOk()->assertJsonPath("meeting.attendance.{$this->ravi->id}", 'absent');

        // The admin sees what the secretary recorded.
        $admin = $this->getJson("/api/v1/admin/chapters/{$this->chapter->id}/activity", $this->headers())->json();
        $this->assertSame(1, $admin['totals']['meetings']);

        $this->deleteJson("/api/v1/my/chapters/{$this->chapter->id}/meetings/{$meetingId}", [], $secretary)->assertOk();
        $this->assertSame(0, $this->chapter->meetings()->count());
    }

    public function test_president_and_vice_president_can_also_take_the_roll_call(): void
    {
        $this->assign($this->ravi, 'president');
        $this->assign($this->meera, 'vice_president');

        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/meetings", $this->rollCall(), $this->headers('member', '+919800000001'))->assertCreated();
        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/meetings", $this->rollCall(), $this->headers('member', '+919800000002'))
            ->assertOk()->assertJson(['message' => 'Meeting updated.']);
    }

    public function test_ordinary_members_cannot_manage_meetings(): void
    {
        $member = $this->headers('member', '+919876543210');

        $this->getJson("/api/v1/my/chapters/{$this->chapter->id}/manage", $member)->assertStatus(403);
        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/meetings", $this->rollCall(), $member)->assertStatus(403);
        $this->assertSame(0, $this->chapter->meetings()->count());
    }

    public function test_a_leader_cannot_manage_another_chapter(): void
    {
        $this->assign($this->asha, 'secretary');
        $other = Chapter::create(['name' => 'Kothrud Chapter', 'city' => 'Pune']);
        $om = $this->seat($other, 'Om', '+919811111111');
        $other->meetings()->create(['held_on' => '2026-12-01']);
        $otherMeeting = $other->meetings()->value('id');
        $secretary = $this->headers('member', '+919876543210');

        $this->getJson("/api/v1/my/chapters/{$other->id}/manage", $secretary)->assertStatus(403);
        $this->postJson("/api/v1/my/chapters/{$other->id}/meetings", [
            'held_on' => '2026-12-01', 'attendance' => [['member_id' => $om->id, 'status' => 'absent']],
        ], $secretary)->assertStatus(403);
        // Using my own chapter's URL with another chapter's meeting id finds nothing.
        $this->deleteJson("/api/v1/my/chapters/{$this->chapter->id}/meetings/{$otherMeeting}", [], $secretary)->assertNotFound();
        // And my roll call cannot include people from another chapter.
        $this->postJson("/api/v1/my/chapters/{$this->chapter->id}/meetings", [
            'held_on' => '2026-12-01', 'attendance' => [['member_id' => $om->id, 'status' => 'absent']],
        ], $secretary)->assertStatus(422);
    }

    public function test_losing_the_role_removes_access(): void
    {
        $this->assign($this->asha, 'secretary');
        $this->getJson("/api/v1/my/chapters/{$this->chapter->id}/manage", $this->headers('member', '+919876543210'))->assertOk();

        $this->assign($this->asha, null);
        $this->getJson("/api/v1/my/chapters/{$this->chapter->id}/manage", $this->headers('member', '+919876543210'))->assertStatus(403);
    }

    public function test_my_chapters_lists_the_leadership_team(): void
    {
        $this->assign($this->meera, 'secretary');
        $this->assign($this->ravi, 'president');

        $mine = $this->getJson('/api/v1/my/chapters', $this->headers('member', '+919800000002'))->assertOk()->json('chapters.0');

        $this->assertSame('secretary', $mine['me']['leadership_role']);
        $this->assertSame(['president', 'secretary'], array_column($mine['leadership'], 'role'));
        $this->assertSame('Ravi', $mine['leadership'][0]['name']);
    }
}
