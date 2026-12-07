<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\ChapterMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ChapterTest extends TestCase
{
    use RefreshDatabase;

    private function makeChapter(array $overrides = []): Chapter
    {
        return Chapter::create(array_merge([
            'name' => 'Andheri Chapter',
            'city' => 'Mumbai',
            'area' => 'Andheri West',
            'meets' => 'Tuesdays, 7:30 AM',
            'latitude' => 19.1364,
            'longitude' => 72.8296,
        ], $overrides));
    }

    private function fillChapter(Chapter $chapter, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $chapter->members()->create([
                'name' => "Member {$i}",
                'phone' => '+9190000000' . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'age' => 30,
                'business_name' => "Business {$i}",
                'business_type' => 'Other',
            ]);
        }
    }

    private function joinPayload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Asha Kulkarni',
            'phone' => '+91 98765 43210',
            'age' => 34,
            'business_name' => 'Asha Bakes',
            'business_type' => 'Food & beverage',
        ], $overrides);
    }

    private function adminHeaders(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);

        return ['Authorization' => 'Bearer ' . $admin->createToken('t')->plainTextToken];
    }

    public function test_public_chapter_list_shows_seat_counts(): void
    {
        $chapter = $this->makeChapter();
        $this->fillChapter($chapter, 3);

        $this->getJson('/api/v1/chapters')
            ->assertOk()
            ->assertJsonPath('chapters.0.name', 'Andheri Chapter')
            ->assertJsonPath('chapters.0.members_count', 3)
            ->assertJsonPath('chapters.0.capacity', 20)
            ->assertJsonPath('chapters.0.seats_left', 17)
            ->assertJsonMissingPath('chapters.0.members');
    }

    public function test_visitor_can_join_a_chapter(): void
    {
        $chapter = $this->makeChapter();

        $this->postJson("/api/v1/chapters/{$chapter->id}/join", $this->joinPayload())
            ->assertCreated()
            ->assertJsonPath('chapter.seats_left', 19);

        $member = ChapterMember::first();
        $this->assertSame('+919876543210', $member->phone);
        $this->assertSame('Asha Bakes', $member->business_name);
    }

    public function test_full_chapter_refuses_a_21st_member(): void
    {
        $chapter = $this->makeChapter();
        $this->fillChapter($chapter, 20);

        $this->postJson("/api/v1/chapters/{$chapter->id}/join", $this->joinPayload())
            ->assertStatus(409)
            ->assertJsonPath('chapter.seats_left', 0);

        $this->assertSame(20, $chapter->members()->count());
    }

    public function test_same_phone_cannot_join_a_chapter_twice(): void
    {
        $chapter = $this->makeChapter();

        $this->postJson("/api/v1/chapters/{$chapter->id}/join", $this->joinPayload())->assertCreated();
        $this->postJson("/api/v1/chapters/{$chapter->id}/join", $this->joinPayload(['phone' => '+919876543210']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');

        $this->assertSame(1, $chapter->members()->count());
    }

    public function test_join_validates_age_and_phone(): void
    {
        $chapter = $this->makeChapter();

        $this->postJson("/api/v1/chapters/{$chapter->id}/join", $this->joinPayload(['age' => 16, 'phone' => '12']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['age', 'phone']);

        $this->postJson('/api/v1/chapters/9999/join', $this->joinPayload())->assertNotFound();
    }

    public function test_admin_can_create_a_chapter(): void
    {
        $this->withHeaders($this->adminHeaders())
            ->postJson('/api/v1/admin/chapters', [
                'name' => 'Kothrud Chapter',
                'city' => 'Pune',
                'area' => 'Kothrud',
                'meets' => 'Mondays, 8:00 AM',
                'latitude' => 18.5074,
                'longitude' => 73.8077,
            ])
            ->assertCreated()
            ->assertJsonPath('chapter.name', 'Kothrud Chapter')
            ->assertJsonPath('chapter.seats_left', 20);

        $this->assertDatabaseHas('chapters', ['name' => 'Kothrud Chapter', 'city' => 'Pune']);
    }

    public function test_chapter_names_are_unique_within_a_city(): void
    {
        $this->makeChapter();
        $headers = $this->adminHeaders();

        $this->withHeaders($headers)
            ->postJson('/api/v1/admin/chapters', ['name' => 'Andheri Chapter', 'city' => 'Mumbai'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');

        $this->withHeaders($headers)
            ->postJson('/api/v1/admin/chapters', ['name' => 'Andheri Chapter', 'city' => 'Pune'])
            ->assertCreated();
    }

    public function test_only_admins_can_manage_chapters(): void
    {
        $this->postJson('/api/v1/admin/chapters', ['name' => 'X', 'city' => 'Y'])->assertUnauthorized();
        $this->getJson('/api/v1/admin/chapters')->assertUnauthorized();

        $member = User::factory()->create(['role' => 'member']);
        $token = $member->createToken('t')->plainTextToken;
        $this->withHeaders(['Authorization' => "Bearer {$token}"])
            ->postJson('/api/v1/admin/chapters', ['name' => 'X', 'city' => 'Y'])
            ->assertForbidden();
    }

    public function test_admin_sees_members_and_removing_one_frees_a_seat(): void
    {
        $chapter = $this->makeChapter();
        $this->fillChapter($chapter, 20);
        $headers = $this->adminHeaders();

        $this->withHeaders($headers)->getJson('/api/v1/admin/chapters')
            ->assertOk()
            ->assertJsonPath('totals.members', 20)
            ->assertJsonPath('totals.full_chapters', 1);

        $response = $this->withHeaders($headers)->getJson("/api/v1/admin/chapters/{$chapter->id}/members")
            ->assertOk()
            ->assertJsonCount(20, 'members');

        $this->withHeaders($headers)->getJson('/api/v1/admin/chapter-members/recent')
            ->assertOk()
            ->assertJsonPath('members.0.chapter.name', 'Andheri Chapter');

        $memberId = $response->json('members.0.id');
        $this->withHeaders($headers)->deleteJson("/api/v1/admin/chapters/{$chapter->id}/members/{$memberId}")->assertOk();

        $this->postJson("/api/v1/chapters/{$chapter->id}/join", $this->joinPayload())->assertCreated();
    }

    public function test_new_users_cannot_pick_their_own_role(): void
    {
        $this->postJson('/api/v1/auth/otp/send', ['phone' => '+15550001111']);
        $otp = Cache::get('otp_+15550001111');

        $this->postJson('/api/v1/auth/otp/verify', [
            'phone' => '+15550001111',
            'otp' => (string) $otp,
            'role' => 'admin',
        ])->assertOk()->assertJsonPath('user.role', 'member');
    }

    public function test_make_admin_command_promotes_a_phone_number(): void
    {
        $this->artisan('blis:make-admin', ['phone' => '+91 99999 00000', '--name' => 'Sahil'])->assertSuccessful();

        $user = User::where('phone', '+919999900000')->first();
        $this->assertSame('admin', $user->role);
        $this->assertNotNull($user->wallet);
    }
}
