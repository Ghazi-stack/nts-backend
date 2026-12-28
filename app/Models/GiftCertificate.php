<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GiftCertificate extends Model
{
    public const STATUSES = ['pending', 'active', 'disabled', 'expired'];

    protected $connection = 'tenant';

    protected $fillable = [
        'store_id', 'code', 'amount', 'balance', 'currency_code', 'status',
        'sender_name', 'sender_email', 'recipient_name', 'recipient_email',
        'message', 'template', 'order_number', 'purchase_order_id', 'expires_at', 'emailed_at', 'created_by',
    ];

    protected $casts = ['expires_at' => 'datetime', 'emailed_at' => 'datetime'];

    public function entries()
    {
        return $this->hasMany(GiftCertificateEntry::class)->orderBy('id');
    }

    /** The status now: expired past its expiry date or without a balance left, as in BigCommerce. */
    public function currentStatus(): string
    {
        return in_array($this->status, ['active', 'pending'], true) && ($this->expires_at?->isPast() || (float) $this->balance <= 0)
            ? 'expired'
            : (string) $this->status;
    }
}
