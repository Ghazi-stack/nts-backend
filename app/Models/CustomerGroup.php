<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A BigCommerce customer group. Customers, price lists and promotions refer
 * to a group by its name (customers.customer_group).
 */
class CustomerGroup extends Model
{
    protected $connection = 'tenant';

    public const ACCESS_TYPES = ['all', 'specific', 'none'];
    public const RULE_TYPES = ['all', 'category', 'product'];
    public const RULE_METHODS = ['percent', 'fixed', 'price'];

    protected $fillable = [
        'store_id',
        'name',
        'is_default',
        'is_group_for_guests',
        'category_access_type',
        'category_access_ids',
        'discount_rules',
    ];

    protected $casts = [
        'is_default'          => 'boolean',
        'is_group_for_guests' => 'boolean',
        'category_access_ids' => 'array',
        'discount_rules'      => 'array',
    ];
}
