<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The email a guest entered at checkout, keyed by the guest session. */
class AbandonedCartGuestEmail extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'session_id',
        'email',
        'marketing_consent',
    ];

    protected $casts = [
        'marketing_consent' => 'boolean',
    ];
}
