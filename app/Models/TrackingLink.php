<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TrackingLink extends Model
{
    use HasFactory;

    protected $fillable = [
        'campaign_id',
        'user_id',
        'unique_hash',
    ];

    /**
     * Get the campaign associated with the tracking link.
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * Get the user who generated this tracking link.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the clicks generated via this tracking link.
     */
    public function clicks(): HasMany
    {
        return $this->hasMany(Click::class);
    }

    /**
     * Get the conversions generated via this tracking link.
     */
    public function conversions(): HasMany
    {
        return $this->hasMany(Conversion::class);
    }
}
