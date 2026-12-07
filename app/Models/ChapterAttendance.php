<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChapterAttendance extends Model
{
    /**
     * Present, late and substitute all count as the seat being covered;
     * only "absent" counts against the member, as in BNI.
     */
    public const STATUSES = ['present', 'late', 'substitute', 'absent'];

    protected $fillable = ['chapter_meeting_id', 'chapter_member_id', 'status'];

    public function meeting(): BelongsTo
    {
        return $this->belongsTo(ChapterMeeting::class, 'chapter_meeting_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(ChapterMember::class, 'chapter_member_id');
    }
}
