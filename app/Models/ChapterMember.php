<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChapterMember extends Model
{
    protected $fillable = [
        'chapter_id',
        'name',
        'phone',
        'age',
        'business_name',
        'business_type',
        'leadership_role',
    ];

    /**
     * A chapter's leadership team, as in BNI. Any of them can run the weekly
     * roll call; the Secretary/Treasurer is the one who usually does.
     */
    public const LEADERSHIP_ROLES = [
        'president' => 'President',
        'vice_president' => 'Vice President',
        'secretary' => 'Secretary/Treasurer',
    ];

    public function isLeader(): bool
    {
        return $this->leadership_role !== null;
    }

    protected function casts(): array
    {
        return [
            'age' => 'integer',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(ChapterAttendance::class);
    }

    /**
     * Normalise a phone number to "+digits" (or just digits) so the same
     * number typed with spaces or dashes is recognised as one person.
     */
    public static function normalizePhone(string $phone): string
    {
        $phone = trim($phone);
        $digits = preg_replace('/\D/', '', $phone);

        return (str_starts_with($phone, '+') ? '+' : '') . $digits;
    }
}
