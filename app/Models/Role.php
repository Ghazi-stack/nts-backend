<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    protected $connection = 'central';

    protected $fillable = [
        'name',
        'slug',
        'user_role_id',
    ];
}
