<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A gift certificate a shopper is about to buy. */
class CartGiftCertificate extends Model
{
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id', 'user_id', 'session_id', 'currency_code', 'amount', 'sender_name', 'sender_email',
        'recipient_name', 'recipient_email', 'message', 'template',
    ];
}
