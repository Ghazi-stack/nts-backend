<?php

namespace App\Models;

use App\Models\User;
use App\Models\Store;
use App\Models\Payment;
use App\Models\Customer;
use App\Models\Shipment;
use App\Models\OrderItem;
use App\Models\OrderNote;
use App\Models\BillingInformation;
use App\Models\ShippingDestination;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'user_id',
        'session_id',
        'order_number',
        'billing_information_id',
        'name',
        'email',
        'phone',
        'address',
        'status',
        'is_draft',
        'isdrafturl',
        'device_type',
        'user_type',
        'channel',
        'shipping_cost',
        'shipping_provider',
        'shipping_method',
        'comments',
        'total_amount',
        'currency_code',
        'currency_symbol',
        'exchange_rate',
        'display_currency_code',
        'display_currency_symbol',
        'display_exchange_rate',
        'discountAmount',
        'manual_discount',
        'coupon_code',
        'tracking_number',
        'tracking_carrier_code',
        'tracking_carrier_name',
        'shipped_at',
        'customer_id',
        'staff_notes',
        'newsletter',
        'ip_address',
        'order_place_country',
        'email_invoice',
        'is_save_address_for_shipping',
        'is_save_address_for_billing',
        'billing_same',
        'billing_address',
    ];
    protected $casts = [
        'is_draft'   => 'boolean',
        'shipped_at' => 'datetime',
        'newsletter' => 'boolean',
        'email_invoice' => 'boolean',
        'is_save_address_for_shipping' => 'boolean',
        'is_save_address_for_billing' => 'boolean',
        'billing_same' => 'boolean',
        'billing_address' => 'array',
        'exchange_rate' => 'decimal:6',
        'display_exchange_rate' => 'decimal:6',
    ];

    /**
     * An unassigned order number must be stored as NULL. The tenant index
     * orders_store_order_number_unique permits many NULLs per store but only
     * one empty string, so a blank value would block later orders.
     */
    public function setOrderNumberAttribute($value): void
    {
        $value = is_string($value) ? trim($value) : $value;

        $this->attributes['order_number'] = ($value === null || $value === '')
            ? null
            : (string) $value;
    }
    public function items()
    {
        return $this->hasMany(OrderItem::class)->with('product');
    }

    public function timelines()
    {
        return $this->hasMany(OrderTimeline::class);
    }

    public function shipment()
    {
        return $this->hasOne(Shipment::class)->latest();
    }

    public function manualDiscounts()
    {
        return $this->hasMany(ManualDiscount::class);
    }
    public function messages()
    {
        return $this->hasMany(\App\Models\CustomerMessage::class, 'order_id');
    }
    public function user()
    {
        return $this->belongsTo(User::class);
    }
    public function payment()
    {
        return $this->hasOne(Payment::class);
    }

    public function store()
    {
        return $this->belongsTo(
            Store::class,
            'store_id',
            'legacy_store_id'
        );
    }

    public function resolveCentralStore()
    {
        $storeId = $this->store_id;

        if (!$storeId) {
            return null;
        }

        // Prefer a matching legacy store ID.
        $store = Store::on('central')
            ->where('legacy_store_id', $storeId)
            ->first();

        if ($store) {
            return $store;
        }

        // Fall back to the central registry ID.
        return Store::on('central')
            ->where('id', $storeId)
            ->first();
    }

    public function notes()
    {
        return $this->hasMany(OrderNote::class);
    }
    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }
    public function shipments()
    {
        return $this->hasMany(Shipment::class);
    }
    public function billingInformation()
    {
        return $this->belongsTo(BillingInformation::class);
    }
    public function shippingDestinations()
    {
        return $this->hasMany(ShippingDestination::class);
    }
    public function orderItems()
    {
        return $this->hasMany(OrderItem::class);
    }
    public function returnRequest()
    {
        return $this->hasOne(ReturnRequest::class, 'order_id');
    }
}
