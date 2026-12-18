<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One shipping address of a multi-address order (BigCommerce "consignment"):
 * its address, its shipping method and cost, and the order items shipped
 * there (order_items.consignment_id).
 */
class OrderConsignment extends Model
{
    protected $connection = 'tenant';

    protected $table = 'order_consignments';

    protected $fillable = [
        'store_id',
        'order_id',
        'sequence',
        'first_name',
        'last_name',
        'company_name',
        'email',
        'phone',
        'address_line_1',
        'address_line_2',
        'city',
        'state',
        'zip',
        'country',
        'shipping_method',
        'shipping_provider',
        'shipping_method_id',
        'service_type',
        'shipping_cost',
        'shipping_data',
    ];

    protected $casts = [
        'sequence'           => 'integer',
        'shipping_method_id' => 'integer',
        'shipping_cost'      => 'float',
        'shipping_data'      => 'array',
    ];

    /** @var array<string, bool> Per tenant database: are consignments installed? */
    private static array $installed = [];

    /**
     * Whether this tenant has the consignment schema (order_consignments,
     * order_items.consignment_id and orders.is_multi_address). Until the
     * migration has run on a tenant, multi-address orders are placed as
     * before (one order per address), so nothing breaks before it runs.
     * Only "yes" is remembered, so a running queue worker sees a newly
     * migrated tenant without a restart.
     */
    public static function installed(): bool
    {
        $connection = (new static)->getConnection();
        $key = (string) $connection->getDatabaseName();
        if (self::$installed[$key] ?? false) {
            return true;
        }

        $schema = $connection->getSchemaBuilder();

        return self::$installed[$key] = $schema->hasTable('order_consignments')
            && $schema->hasColumn('order_items', 'consignment_id')
            && $schema->hasColumn('orders', 'is_multi_address')
            && $schema->hasColumn('shipments', 'consignment_id');
    }

    /** The consignment's shipping address, in the API's camelCase shape. */
    public function addressArray(): array
    {
        return [
            'firstName'    => $this->first_name,
            'lastName'     => $this->last_name,
            'companyName'  => $this->company_name,
            'email'        => $this->email,
            'phone'        => $this->phone,
            'addressLine1' => $this->address_line_1,
            'addressLine2' => $this->address_line_2,
            'city'         => $this->city,
            'state'        => $this->state,
            'zip'          => $this->zip,
            'country'      => $this->country,
        ];
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function items()
    {
        return $this->hasMany(OrderItem::class, 'consignment_id');
    }

    public function shipments()
    {
        return $this->hasMany(Shipment::class, 'consignment_id');
    }
}
