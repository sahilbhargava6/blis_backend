<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Chapter extends Model
{
    /**
     * Every chapter is capped at this many members.
     */
    public const CAPACITY = 20;

    protected $fillable = [
        'name',
        'city',
        'area',
        'meets',
        'latitude',
        'longitude',
    ];

    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /**
     * People who have joined this chapter.
     */
    public function members(): HasMany
    {
        return $this->hasMany(ChapterMember::class);
    }

    public function meetings(): HasMany
    {
        return $this->hasMany(ChapterMeeting::class);
    }

    public function referrals(): HasMany
    {
        return $this->hasMany(ChapterReferral::class);
    }

    /**
     * Public view of the chapter with its seat counts (no member details).
     */
    public function toPublicArray(): array
    {
        $memberCount = (int) ($this->members_count ?? $this->members()->count());

        return [
            'id' => $this->id,
            'name' => $this->name,
            'city' => $this->city,
            'area' => $this->area,
            'meets' => $this->meets,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'members_count' => $memberCount,
            'capacity' => self::CAPACITY,
            'seats_left' => max(0, self::CAPACITY - $memberCount),
        ];
    }
}
