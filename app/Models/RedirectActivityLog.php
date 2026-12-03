<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\QueuesStoreMediaCleanup;

class RedirectActivityLog extends Model
{
    use QueuesStoreMediaCleanup;

    protected array $storeMediaAttributes = ['s3_path' => 'redirect_exports'];
    protected $connection = 'tenant';

    protected $table = 'redirect_activity_logs';

    protected $fillable = [
        'store_id',
        'type',
        'total_items',
        'successful',
        'errors',
        'status',
        'file_name',
        'download_url',
        's3_path',
        'error_message',
    ];

    protected $casts = [
        'total_items' => 'integer',
        'successful'  => 'integer',
        'errors'      => 'integer',
    ];
}
