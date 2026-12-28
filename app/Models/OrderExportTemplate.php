<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A custom order export template: which columns, in which order. */
class OrderExportTemplate extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'name', 'format', 'columns', 'created_by'];

    protected $casts = ['columns' => 'array'];
}
