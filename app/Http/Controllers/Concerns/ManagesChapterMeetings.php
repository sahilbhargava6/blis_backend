<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Chapter;
use App\Models\ChapterAttendance;
use App\Models\ChapterMeeting;
use App\Support\ChapterActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Roll-call logic shared by the site admin and a chapter's own leadership team.
 */
trait ManagesChapterMeetings
{
    /**
     * Members with their stats, meetings and totals for one chapter.
     */
    protected function activityPayload(Chapter $chapter, bool $withReferrals): array
    {
        $chapter->loadCount('members');
        $members = $chapter->members()->orderBy('name')->get();
        $stats = ChapterActivity::memberStats($chapter, $members);

        $payload = [
            'chapter' => $chapter->toPublicArray(),
            'members' => $members->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'phone' => $m->phone,
                'age' => $m->age,
                'business_name' => $m->business_name,
                'business_type' => $m->business_type,
                'leadership_role' => $m->leadership_role,
                'created_at' => $m->created_at?->toIso8601String(),
                'stats' => $stats[$m->id],
            ]),
            'meetings' => ChapterActivity::meetings($chapter),
            'totals' => ChapterActivity::totals($chapter),
        ];

        if ($withReferrals) {
            $payload['referrals'] = ChapterActivity::referrals($chapter);
        }

        return $payload;
    }

    protected function meetingDetail(Chapter $chapter, $meetingId): JsonResponse
    {
        $meeting = ChapterMeeting::where('chapter_id', $chapter->id)->findOrFail($meetingId);

        return response()->json([
            'meeting' => [
                'id' => $meeting->id,
                'held_on' => $meeting->held_on->toDateString(),
                'notes' => $meeting->notes,
                'attendance' => $meeting->attendances()->pluck('status', 'chapter_member_id'),
            ],
        ]);
    }

    /**
     * Record a meeting (or update the one already recorded on that date).
     * Members left out of the roll call simply have nothing recorded.
     */
    protected function storeMeeting(Request $request, Chapter $chapter): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            // "Tomorrow" because the server runs on UTC while India/Japan are already on the next day.
            'held_on' => 'required|date_format:Y-m-d|before_or_equal:tomorrow',
            'notes' => 'nullable|string|max:500',
            'attendance' => 'required|array|min:1',
            'attendance.*.member_id' => [
                'required', 'integer', 'distinct',
                Rule::exists('chapter_members', 'id')->where('chapter_id', $chapter->id),
            ],
            'attendance.*.status' => ['required', Rule::in(ChapterAttendance::STATUSES)],
        ], [
            'held_on.before_or_equal' => 'You can only record a meeting that has already happened.',
            'attendance.required' => 'Mark at least one member before saving.',
            'attendance.*.member_id.exists' => 'One of the people in the roll call is not in this chapter.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        [$meeting, $isNew] = DB::transaction(function () use ($chapter, $data) {
            $meeting = ChapterMeeting::firstOrNew(['chapter_id' => $chapter->id, 'held_on' => $data['held_on']]);
            $isNew = ! $meeting->exists;
            $meeting->notes = $data['notes'] ?? null;
            $meeting->save();

            $meeting->attendances()->delete();
            $meeting->attendances()->createMany(array_map(fn ($row) => [
                'chapter_member_id' => $row['member_id'],
                'status' => $row['status'],
            ], $data['attendance']));

            return [$meeting, $isNew];
        });

        return response()->json([
            'message' => $isNew ? 'Meeting recorded.' : 'Meeting updated.',
            'meeting_id' => $meeting->id,
        ], $isNew ? 201 : 200);
    }

    protected function deleteMeeting(Chapter $chapter, $meetingId): JsonResponse
    {
        ChapterMeeting::where('chapter_id', $chapter->id)->findOrFail($meetingId)->delete();

        return response()->json(['message' => 'Meeting deleted.']);
    }
}
