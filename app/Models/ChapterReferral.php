<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChapterReferral extends Model
{
    public const STATUSES = ['open', 'won', 'lost'];

    protected $fillable = [
        'chapter_id',
        'from_member_id',
        'to_member_id',
        'contact_name',
        'contact_phone',
        'details',
        'status',
        'business_value',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'business_value' => 'float',
            'closed_at' => 'datetime',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function fromMember(): BelongsTo
    {
        return $this->belongsTo(ChapterMember::class, 'from_member_id');
    }

    public function toMember(): BelongsTo
    {
        return $this->belongsTo(ChapterMember::class, 'to_member_id');
    }

    /**
     * Move the referral to a new status. Closing it stamps the date;
     * reopening clears the value and date again.
     */
    public function applyStatus(string $status, ?float $value): void
    {
        $this->status = $status;
        $this->business_value = $status === 'won' ? $value : null;
        $this->closed_at = $status === 'open' ? null : ($this->closed_at ?? now());
        $this->save();
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'chapter_id' => $this->chapter_id,
            'from' => ['id' => $this->from_member_id, 'name' => $this->fromMember?->name, 'business_name' => $this->fromMember?->business_name],
            'to' => ['id' => $this->to_member_id, 'name' => $this->toMember?->name, 'business_name' => $this->toMember?->business_name],
            'contact_name' => $this->contact_name,
            'contact_phone' => $this->contact_phone,
            'details' => $this->details,
            'status' => $this->status,
            'business_value' => $this->business_value,
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
