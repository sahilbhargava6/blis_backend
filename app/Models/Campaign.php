<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Campaign extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'description',
        'master_affiliate_link',
        'commission_type',
        'total_payout',
    ];

    /**
     * Get the tracking links generated for this campaign.
     */
    public function trackingLinks(): HasMany
    {
        return $this->hasMany(TrackingLink::class);
    }
}
