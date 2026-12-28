<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An order export kept on the server for later download. */
class OrderExportFile extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'file_name', 'format', 'path', 'file_size', 'row_count', 'template_name', 'created_by'];
}
