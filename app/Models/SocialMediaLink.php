<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One social network link of a store (Storefront > Social media links).
 * position is 1..6 when the link is live on the storefront, null otherwise.
 */
class SocialMediaLink extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'network',
        'url',
        'position',
    ];

    protected $casts = [
        'position' => 'integer',
    ];
}
