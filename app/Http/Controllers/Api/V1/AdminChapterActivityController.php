<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ManagesChapterMeetings;
use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\ChapterMember;
use App\Models\ChapterReferral;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin side of chapter activity: weekly meetings with a roll call,
 * the referrals members pass to each other, and the leadership team.
 */
class AdminChapterActivityController extends Controller
{
    use ManagesChapterMeetings;
    /**
     * Everything the chapter page needs in one call.
     */
    public function show($id)
    {
        return response()->json($this->activityPayload(Chapter::findOrFail($id), withReferrals: true));
    }

    /**
     * One meeting's roll call, for editing.
     */
    public function meeting($id, $meetingId)
    {
        return $this->meetingDetail(Chapter::findOrFail($id), $meetingId);
    }

    public function saveMeeting(Request $request, $id)
    {
        return $this->storeMeeting($request, Chapter::findOrFail($id));
    }

    public function destroyMeeting($id, $meetingId)
    {
        return $this->deleteMeeting(Chapter::findOrFail($id), $meetingId);
    }

    /**
     * Give a member a leadership role, or take it away (role = null).
     * Each role has one holder, so giving it to someone moves it from whoever had it.
     */
    public function assignRole(Request $request, $id, $memberId)
    {
        $chapter = Chapter::findOrFail($id);
        $member = ChapterMember::where('chapter_id', $chapter->id)->findOrFail($memberId);

        $validator = Validator::make($request->all(), [
            'role' => ['present', 'nullable', Rule::in(array_keys(ChapterMember::LEADERSHIP_ROLES))],
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }
        $role = $request->input('role');

        $previous = DB::transaction(function () use ($chapter, $member, $role) {
            Chapter::whereKey($chapter->id)->lockForUpdate()->first();
            $previous = $role
                ? ChapterMember::where('chapter_id', $chapter->id)->where('leadership_role', $role)->whereKeyNot($member->id)->first()
                : null;
            $previous?->update(['leadership_role' => null]);
            $member->update(['leadership_role' => $role]);

            return $previous;
        });

        $message = $role
            ? "{$member->name} is now ".ChapterMember::LEADERSHIP_ROLES[$role].($previous ? " (taking over from {$previous->name})." : '.')
            : "{$member->name} no longer has a leadership role.";

        return response()->json(['message' => $message]);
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
