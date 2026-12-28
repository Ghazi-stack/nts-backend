<?php

namespace App\Models;

use App\Models\User;
use App\Models\Store;
use Illuminate\Database\Eloquent\Model;

class Shipment extends Model
{
    use \App\Models\Concerns\FormatsStoreDates;

    /** Store-local formatted copies in the JSON (FormatsStoreDates). */
    protected array $storeLocalDateTimes = ['created_at'];
    protected array $storeLocalDates = ['date_shipped'];

    protected $connection = 'tenant';
     protected $fillable = [
        'order_id',
        'store_id',
        'shipped_to',
        'date_shipped',
        'shipping_method',
        'tracking_carrie',
        'shipped_by',
        'packing_slip_note',
        'tracking_number',
        // Multi-address orders only: the consignment (shipping address) shipped.
        'consignment_id',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    /** Products and quantities of this shipment; none: the whole order. */
    public function items()
    {
        return $this->hasMany(ShipmentItem::class);
    }

    public function consignment()
    {
        return $this->belongsTo(OrderConsignment::class, 'consignment_id');
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * (Optional) Shipment can be linked to a User (if needed)
     */
    public function user()
    {
        // ECOMAPI-12: user_id is a tenant shopper ID. Never resolve it against
        // central users (on api/dashboard/* the User model defaults to central).
        $user = (new User())->setConnection('tenant');

        return $this->newBelongsTo($user->newQuery(), $this, 'user_id', $user->getKeyName(), 'user');
    }
}
