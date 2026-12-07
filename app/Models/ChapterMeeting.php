<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChapterMeeting extends Model
{
    protected $fillable = ['chapter_id', 'held_on', 'notes'];

    protected function casts(): array
    {
        return ['held_on' => 'date:Y-m-d'];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(ChapterAttendance::class);
    }
}
