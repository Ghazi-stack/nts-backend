<?php

namespace App\Models;

use App\Models\Order;
use App\Models\Store;
use App\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class OrderItem extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = [
        'order_id', 
        'product_id', 
        'quantity', 
        'price',
        'store_id', // ✅ Added 'store_id' to fillable attributes
        // Multi-address orders only (set after OrderConsignment::installed()).
        'consignment_id',
        // Custom products (set after OrderItem::customInstalled()).
        'product_name',
        'product_sku',
        'is_custom',
    ];

    protected $casts = [
        'is_custom' => 'boolean',
    ];

    /** @var array<string, bool> Per tenant database: custom-product columns exist. */
    private static array $customInstalled = [];

    /**
     * Whether the custom-product migration has run on this tenant. Before it,
     * a custom line is refused with a clear message instead of an SQL error.
     * Only "yes" is remembered, so a queue worker sees a newly migrated tenant.
     */
    public static function customInstalled(): bool
    {
        $connection = (new static)->getConnection();
        $key = (string) $connection->getDatabaseName();
        if (self::$customInstalled[$key] ?? false) {
            return true;
        }

        $schema = $connection->getSchemaBuilder();

        return self::$customInstalled[$key] = $schema->hasColumn('order_items', 'is_custom')
            && $schema->hasColumn('order_items', 'product_name')
            && $schema->hasColumn('order_items', 'product_sku');
    }

    /**
     * The item columns that order lists and detail load: the base columns,
     * plus consignment_id (multi-address) and the custom product columns
     * when this tenant has them. Without them a consignment's items and a
     * custom line's name would come back empty.
     */
    public static function summaryColumns(): array
    {
        $columns = ['id', 'order_id', 'product_id', 'quantity', 'price'];
        if (OrderConsignment::installed()) {
            $columns[] = 'consignment_id';
        }
        if (self::customInstalled()) {
            array_push($columns, 'product_name', 'product_sku', 'is_custom');
        }

        return $columns;
    }

    /** A custom product line ("Add a custom product"): no catalog product. */
    public function isCustomLine(): bool
    {
        return (bool) ($this->attributes['is_custom'] ?? false);
    }

    /** The line's name: its own for a custom product, else the product's. */
    public function displayName(): string
    {
        if ($this->isCustomLine()) {
            return (string) ($this->attributes['product_name'] ?? '');
        }

        return (string) ($this->product->name ?? $this->attributes['product_name'] ?? '');
    }

    /**
     * A custom product line in the shape order responses give a product
     * (ProductResource's main keys): id null, its own name and SKU, no
     * images, no weight, no stock. isCustom tells it apart; catalog
     * products carry isCustom false where responses add it.
     */
    public function customProductArray(): array
    {
        return [
            'id'             => null,
            'productId'      => null,
            'isCustom'       => true,
            'name'           => $this->displayName(),
            'slug'           => null,
            'sku'            => $this->displaySku(),
            'price'          => (float) $this->price,
            'quantity'       => (int) $this->quantity,
            'image'          => [],
            'images'         => [],
            'dimensions'     => ['weight' => 0, 'width' => 0, 'height' => 0, 'depth' => 0],
            'trackInventory' => false,
            'currentStock'   => null,
            'freeShipping'   => false,
            'categoryIds'    => [],
            'brand'          => null,
        ];
    }

    /** The line's SKU: its own for a custom product, else the product's. */
    public function displaySku(): ?string
    {
        if ($this->isCustomLine()) {
            return $this->attributes['product_sku'] ?? null;
        }

        return $this->product->sku ?? $this->attributes['product_sku'] ?? null;
    }

    /** The shipping address (consignment) of a multi-address order's item. */
    public function consignment()
    {
        return $this->belongsTo(OrderConsignment::class, 'consignment_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }
    public function store()
    {
        return $this->belongsTo(Store::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
