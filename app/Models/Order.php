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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, SoftDeletes, \App\Models\Concerns\FormatsStoreDates;

    /** Store-local formatted copies in the JSON (FormatsStoreDates). */
    protected array $storeLocalDateTimes = ['created_at', 'shipped_at'];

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
        'promotion_discount',
        'gift_certificate_amount',
        'gift_certificate_purchases',
        'store_credit_amount',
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
        // Not fillable: written only by the multi-address paths, after
        // OrderConsignment::installed() confirmed the column exists.
        'is_multi_address' => 'boolean',
        'exchange_rate' => 'decimal:6',
        'display_exchange_rate' => 'decimal:6',
        'has_backorder' => 'boolean',
    ];

    protected static function booted(): void
    {
        // BigCommerce: a completed order leaves "On Backorder" for good; the
        // backordered quantities stay on its lines.
        static::saving(function (Order $order): void {
            if ($order->isDirty('status') && in_array($order->status, ['Completed', 'Cancelled'], true)
                && !empty($order->getAttributes()['has_backorder'])) {
                $order->has_backorder = false;
            }
        });
    }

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

    // ------------------------------------------------------------------
    // Public order identifier
    //
    // Placed orders are identified externally by order_number (unique per
    // store: orders_store_order_number_unique). Draft orders have no number
    // and are identified by the internal id. The two lookups are never
    // mixed and never fall back to each other: an order number can equal
    // another order's internal id. orders.id stays the primary key for
    // every relation.
    // ------------------------------------------------------------------

    /** The identifier an API returns as the order's id. */
    public function getPublicIdAttribute(): int|string|null
    {
        return $this->is_draft ? $this->getKey() : $this->order_number;
    }

    /** Placed (non-draft) order with this order number. */
    public function scopeWhereOrderNumber(Builder $query, mixed $orderNumber): Builder
    {
        $number = self::normalizeOrderNumber($orderNumber);
        if ($number === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($this->qualifyColumn('is_draft'), false)
            ->where($this->qualifyColumn('order_number'), $number);
    }

    /** Draft order with this internal id. */
    public function scopeWhereDraftId(Builder $query, mixed $draftId): Builder
    {
        $id = self::normalizeDraftId($draftId);
        if ($id === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where($this->qualifyColumn('is_draft'), true)
            ->where($this->getQualifiedKeyName(), $id);
    }

    /**
     * Order numbers are compared as stored strings (leading zeros kept);
     * integers are accepted for clients that send them as numbers.
     */
    public static function normalizeOrderNumber(mixed $value): ?string
    {
        if (is_int($value)) {
            return $value > 0 ? (string) $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return ($value === '' || strlen($value) > 255) ? null : $value;
    }

    public static function normalizeDraftId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);

        return ($value !== '' && strlen($value) <= 18 && ctype_digit($value) && (int) $value > 0)
            ? (int) $value
            : null;
    }

    /**
     * The isDraft lookup hint of an endpoint shared by drafts and placed
     * orders: true, false, or null when absent.
     *
     * @throws \InvalidArgumentException when present but not a boolean
     */
    public static function draftHint(mixed $raw): ?bool
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $hint = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($hint === null) {
            throw new \InvalidArgumentException('isDraft must be 1 or 0.');
        }

        return $hint;
    }

    /**
     * Resolve an order on an endpoint shared by drafts and placed orders.
     * With a hint only that lookup runs. Without one, the identifier is a
     * placed order number; drafts always require an explicit isDraft=1 hint.
     *
     * @param  Builder  $query  already scoped (store, owner, ...)
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     */
    public static function findByPublicIdOrFail(Builder $query, mixed $identifier, ?bool $isDraft): self
    {
        return (clone $query)
            ->when($isDraft === true,
                fn (Builder $q) => $q->whereDraftId($identifier),
                fn (Builder $q) => $q->whereOrderNumber($identifier))
            ->firstOrFail();
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class)->with('product');
    }

    /** Gift certificates bought with this order. */
    public function purchasedGiftCertificates()
    {
        return $this->hasMany(GiftCertificate::class, 'purchase_order_id');
    }

    /** Gift certificates this order was paid with. */
    public function giftCertificateRedemptions()
    {
        return $this->hasMany(GiftCertificateEntry::class, 'order_id')->where('event', 'redeemed')->with('certificate');
    }

    public function orderPromotions()
    {
        return $this->hasMany(OrderPromotion::class);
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
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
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
    /**
     * Multi-address orders: one consignment per shipping address, in order.
     * Empty for every other order.
     */
    public function consignments()
    {
        return $this->hasMany(OrderConsignment::class)->orderBy('sequence')->orderBy('id');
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

    /** All return requests of the order (returnRequest() is the first one). */
    public function returnRequests()
    {
        return $this->hasMany(ReturnRequest::class, 'order_id');
    }

    /** Refunds issued on the order (BigCommerce-style refund records). */
    public function refunds()
    {
        return $this->hasMany(OrderRefund::class);
    }
}
