<?php

namespace App\Support;

use App\Models\Chapter;
use App\Models\ChapterAttendance;
use App\Models\ChapterMeeting;
use App\Models\ChapterMember;
use App\Models\ChapterReferral;
use Illuminate\Support\Collection;

/**
 * Attendance and referral numbers for a chapter, per member and in total.
 */
class ChapterActivity
{
    /**
     * Per-member stats keyed by member id.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function memberStats(Chapter $chapter, Collection $members): array
    {
        $meetingIds = ChapterMeeting::where('chapter_id', $chapter->id)->pluck('id');

        $attendance = ChapterAttendance::whereIn('chapter_meeting_id', $meetingIds)
            ->selectRaw('chapter_member_id, status, count(*) as total')
            ->groupBy('chapter_member_id', 'status')
            ->get()
            ->groupBy('chapter_member_id');

        $referrals = ChapterReferral::where('chapter_id', $chapter->id)->get(['from_member_id', 'to_member_id', 'status', 'business_value']);

        $stats = [];
        foreach ($members as $member) {
            $counts = array_fill_keys(ChapterAttendance::STATUSES, 0);
            foreach ($attendance->get($member->id, collect()) as $row) {
                $counts[$row->status] = (int) $row->total;
            }
            $recorded = array_sum($counts);

            $given = $referrals->where('from_member_id', $member->id);
            $received = $referrals->where('to_member_id', $member->id);

            $stats[$member->id] = [
                'attendance' => $counts + [
                    'recorded' => $recorded,
                    // Late and substitute still cover the seat; only absences count against it.
                    'rate' => $recorded ? round(($recorded - $counts['absent']) / $recorded * 100) : null,
                ],
                'referrals_given' => $given->count(),
                'referrals_received' => $received->count(),
                // Business closed by others from leads this member passed on.
                'business_generated' => (float) $given->where('status', 'won')->sum('business_value'),
                // Business this member closed from leads they were given.
                'business_won' => (float) $received->where('status', 'won')->sum('business_value'),
            ];
        }

        return $stats;
    }

    /**
     * Meetings newest first, each with its roll-call counts.
     */
    public static function meetings(Chapter $chapter): Collection
    {
        return ChapterMeeting::where('chapter_id', $chapter->id)
            ->withCount([
                'attendances as present_count' => fn ($q) => $q->where('status', 'present'),
                'attendances as late_count' => fn ($q) => $q->where('status', 'late'),
                'attendances as substitute_count' => fn ($q) => $q->where('status', 'substitute'),
                'attendances as absent_count' => fn ($q) => $q->where('status', 'absent'),
            ])
            ->orderByDesc('held_on')
            ->get()
            ->map(fn (ChapterMeeting $m) => [
                'id' => $m->id,
                'held_on' => $m->held_on->toDateString(),
                'notes' => $m->notes,
                'present' => $m->present_count,
                'late' => $m->late_count,
                'substitute' => $m->substitute_count,
                'absent' => $m->absent_count,
            ]);
    }

    public static function totals(Chapter $chapter): array
    {
        $meetingIds = ChapterMeeting::where('chapter_id', $chapter->id)->pluck('id');
        $recorded = ChapterAttendance::whereIn('chapter_meeting_id', $meetingIds)->count();
        $absent = ChapterAttendance::whereIn('chapter_meeting_id', $meetingIds)->where('status', 'absent')->count();
        $referrals = ChapterReferral::where('chapter_id', $chapter->id);

        return [
            'meetings' => $meetingIds->count(),
            'attendance_rate' => $recorded ? round(($recorded - $absent) / $recorded * 100) : null,
            'referrals' => (clone $referrals)->count(),
            'open_referrals' => (clone $referrals)->where('status', 'open')->count(),
            'won_referrals' => (clone $referrals)->where('status', 'won')->count(),
            'business_value' => (float) (clone $referrals)->where('status', 'won')->sum('business_value'),
        ];
    }

    /**
     * Referrals of a chapter, newest first, optionally limited to those touching one member.
     */
    public static function referrals(Chapter $chapter, ?ChapterMember $member = null): Collection
    {
        return ChapterReferral::with(['fromMember:id,name,business_name', 'toMember:id,name,business_name'])
            ->where('chapter_id', $chapter->id)
            ->when($member, fn ($q) => $q->where(fn ($q) => $q->where('from_member_id', $member->id)->orWhere('to_member_id', $member->id)))
            ->latest()
            ->latest('id')
            ->get()
            ->map(fn (ChapterReferral $r) => $r->toApiArray());
    }
}
