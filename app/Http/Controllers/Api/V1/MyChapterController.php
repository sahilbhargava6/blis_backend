<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ChapterMeeting;
use App\Models\ChapterMember;
use App\Models\ChapterReferral;
use App\Support\ChapterActivity;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The signed-in user's chapter seats. A user owns a seat when the phone
 * number they signed in with is the one used on the join form.
 */
class MyChapterController extends Controller
{
    private function seats(Request $request): Collection
    {
        $phone = ChapterMember::normalizePhone((string) $request->user()->phone);

        return ChapterMember::with('chapter')->where('phone', $phone)->get();
    }

    public function index(Request $request)
    {
        $chapters = $this->seats($request)->map(function (ChapterMember $me) {
            $chapter = $me->chapter;
            $chapter->loadCount('members');
            $mates = $chapter->members()->orderBy('name')->get();
            $stats = ChapterActivity::memberStats($chapter, collect([$me]))[$me->id];

            // My status at recent meetings: every meeting since I joined, plus any I was marked at.
            $statuses = $me->attendances()->pluck('status', 'chapter_meeting_id');
            $attendance = ChapterMeeting::where('chapter_id', $chapter->id)
                ->where(fn ($q) => $q->whereDate('held_on', '>=', $me->created_at->toDateString())->orWhereIn('id', $statuses->keys()))
                ->orderByDesc('held_on')
                ->limit(12)
                ->get()
                ->map(fn ($m) => ['held_on' => $m->held_on->toDateString(), 'status' => $statuses[$m->id] ?? null]);

            return [
                'chapter' => $chapter->toPublicArray(),
                'me' => ['id' => $me->id, 'name' => $me->name, 'business_name' => $me->business_name, 'joined_at' => $me->created_at?->toIso8601String()],
                'stats' => $stats,
                'members' => $mates->reject(fn ($m) => $m->id === $me->id)->values()->map(fn ($m) => [
                    'id' => $m->id,
                    'name' => $m->name,
                    'business_name' => $m->business_name,
                    'business_type' => $m->business_type,
                ]),
                'attendance' => $attendance,
                'referrals' => ChapterActivity::referrals($chapter, $me),
            ];
        });

        return response()->json(['chapters' => $chapters]);
    }

    /**
     * Pass a lead to someone else in my chapter.
     */
    public function storeReferral(Request $request, $chapterId)
    {
        $me = $this->seats($request)->firstWhere('chapter_id', (int) $chapterId);
        if (! $me) {
            return response()->json(['message' => 'You are not a member of this chapter.'], 403);
        }

        $validator = Validator::make($request->all(), [
            'to_member_id' => [
                'required', 'integer', Rule::notIn([$me->id]),
                Rule::exists('chapter_members', 'id')->where('chapter_id', $me->chapter_id),
            ],
            'contact_name' => 'required|string|max:120',
            'contact_phone' => 'nullable|string|max:32',
            'details' => 'nullable|string|max:1000',
        ], [
            'to_member_id.required' => 'Choose who the referral is for.',
            'to_member_id.not_in' => 'You cannot refer business to yourself.',
            'to_member_id.exists' => 'That person is not in your chapter.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $referral = ChapterReferral::create($validator->validated() + [
            'chapter_id' => $me->chapter_id,
            'from_member_id' => $me->id,
        ]);

        return response()->json([
            'message' => 'Referral sent.',
            'referral' => $referral->load('fromMember', 'toMember')->toApiArray(),
        ], 201);
    }

    /**
     * Only the person who received a referral reports how it went,
     * as with BNI's "thank you for closed business".
     */
    public function updateReferral(Request $request, $referralId)
    {
        $referral = ChapterReferral::whereIn('to_member_id', $this->seats($request)->pluck('id'))->find($referralId);
        if (! $referral) {
            return response()->json(['message' => 'Only the member who received this referral can update it.'], 403);
        }

        $validator = AdminChapterActivityController::statusValidator($request);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $referral->applyStatus($request->input('status'), $request->input('business_value'));

        return response()->json([
            'message' => 'Referral updated.',
            'referral' => $referral->load('fromMember', 'toMember')->toApiArray(),
        ]);
    }
}
