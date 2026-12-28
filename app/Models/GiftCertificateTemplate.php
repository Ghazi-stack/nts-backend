<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A gift certificate design the store edited. */
class GiftCertificateTemplate extends Model
{
    protected $connection = 'tenant';

    protected $fillable = ['store_id', 'template', 'html'];
}
