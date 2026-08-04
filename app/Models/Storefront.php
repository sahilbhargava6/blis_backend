<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Storefront extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'store_slug',
        'title',
        'description',
    ];

    /**
     * Get the user who owns the storefront.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the products listed in the storefront.
     */
    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
