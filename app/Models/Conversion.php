<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Conversion extends Model
{
    use HasFactory;

    protected $fillable = [
        'tracking_link_id',
        'amount',
        'status',
        'click_ip',
        'click_id',
        'holding_ends_at',
    ];

    protected $casts = [
        'holding_ends_at' => 'datetime',
        'amount' => 'decimal:2',
    ];

    /**
     * Get the tracking link associated with the conversion.
     */
    public function trackingLink(): BelongsTo
    {
        return $this->belongsTo(TrackingLink::class);
    }
}
