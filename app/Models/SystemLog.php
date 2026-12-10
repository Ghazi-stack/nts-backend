<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SystemLog extends Model
{
    use \App\Models\Concerns\FormatsStoreDates;

    /** Store-local formatted copies in the JSON (FormatsStoreDates). */
    protected array $storeLocalDateTimes = ['logged_at', 'created_at'];

    protected $fillable = [
        'store_id',
        'order_id',
        'customer_id',
        'user_id',
        'severity',
        'type',
        'module',
        'summary',
        'log_data',
        'customer_type',
        'email',
        'logged_at',
    ];

    protected $casts = [
        'log_data'  => 'array',
        'logged_at' => 'datetime',
    ];
}
