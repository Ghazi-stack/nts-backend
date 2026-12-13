<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A store's "Send abandoned cart saver emails" switch. */
class AbandonedCartEmailSetting extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'enabled',
        'defaults_seeded_at',
    ];

    protected $casts = [
        'enabled'            => 'boolean',
        'defaults_seeded_at' => 'datetime',
    ];
}
