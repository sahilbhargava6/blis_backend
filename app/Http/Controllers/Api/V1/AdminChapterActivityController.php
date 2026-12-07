<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\ChapterAttendance;
use App\Models\ChapterMeeting;
use App\Models\ChapterReferral;
use App\Support\ChapterActivity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin side of chapter activity: weekly meetings with a roll call,
 * and the referrals members pass to each other.
 */
class AdminChapterActivityController extends Controller
{
    /**
     * Everything the chapter page needs in one call.
     */
    public function show($id)
    {
        $chapter = Chapter::withCount('members')->findOrFail($id);
        $members = $chapter->members()->orderBy('name')->get();
        $stats = ChapterActivity::memberStats($chapter, $members);

        return response()->json([
            'chapter' => $chapter->toPublicArray(),
            'members' => $members->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'phone' => $m->phone,
                'age' => $m->age,
                'business_name' => $m->business_name,
                'business_type' => $m->business_type,
                'created_at' => $m->created_at?->toIso8601String(),
                'stats' => $stats[$m->id],
            ]),
            'meetings' => ChapterActivity::meetings($chapter),
            'referrals' => ChapterActivity::referrals($chapter),
            'totals' => ChapterActivity::totals($chapter),
        ]);
    }

    /**
     * One meeting's roll call, for editing.
     */
    public function meeting($id, $meetingId)
    {
        $meeting = ChapterMeeting::where('chapter_id', $id)->findOrFail($meetingId);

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
    public function saveMeeting(Request $request, $id)
    {
        $chapter = Chapter::findOrFail($id);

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

    public function destroyMeeting($id, $meetingId)
    {
        ChapterMeeting::where('chapter_id', $id)->findOrFail($meetingId)->delete();

        return response()->json(['message' => 'Meeting deleted.']);
    }

    /**
     * Log a referral between two members of the chapter.
     */
    public function storeReferral(Request $request, $id)
    {
        $chapter = Chapter::findOrFail($id);
        $inChapter = Rule::exists('chapter_members', 'id')->where('chapter_id', $chapter->id);

        $validator = Validator::make($request->all(), [
            'from_member_id' => ['required', 'integer', $inChapter],
            'to_member_id' => ['required', 'integer', 'different:from_member_id', $inChapter],
            'contact_name' => 'required|string|max:120',
            'contact_phone' => 'nullable|string|max:32',
            'details' => 'nullable|string|max:1000',
        ], [
            'to_member_id.different' => 'A member cannot refer business to themselves.',
            'from_member_id.exists' => 'That member is not in this chapter.',
            'to_member_id.exists' => 'That member is not in this chapter.',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $referral = $chapter->referrals()->create($validator->validated());

        return response()->json([
            'message' => 'Referral logged.',
            'referral' => $referral->load('fromMember', 'toMember')->toApiArray(),
        ], 201);
    }

    /**
     * Mark a referral won (with the business value), lost, or open again.
     */
    public function updateReferral(Request $request, $id, $referralId)
    {
        $referral = ChapterReferral::where('chapter_id', $id)->findOrFail($referralId);

        $validator = self::statusValidator($request);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $referral->applyStatus($request->input('status'), $request->input('business_value'));

        return response()->json([
            'message' => 'Referral updated.',
            'referral' => $referral->load('fromMember', 'toMember')->toApiArray(),
        ]);
    }

    public function destroyReferral($id, $referralId)
    {
        ChapterReferral::where('chapter_id', $id)->findOrFail($referralId)->delete();

        return response()->json(['message' => 'Referral deleted.']);
    }

    /**
     * Shared rules for changing a referral's status.
     */
    public static function statusValidator(Request $request): \Illuminate\Validation\Validator
    {
        return Validator::make($request->all(), [
            'status' => ['required', Rule::in(ChapterReferral::STATUSES)],
            'business_value' => 'nullable|required_if:status,won|numeric|min:0|max:9999999999',
        ], [
            'business_value.required_if' => 'Enter the value of the business that was closed.',
        ]);
    }
}
