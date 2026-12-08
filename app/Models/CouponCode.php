<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CouponCode extends Model
{
    protected $table = 'coupon_code';
    protected $connection = 'tenant';

    protected $fillable = [
        'store_id',
        'appliesToCategories',
        'appliesToProducts',
        'categoryIds',
        'productIds',
        'couponCode',
        'couponName',
        'discountAmount',
        'currencyCode',
        'discountType',
        'enabled',
        'excludeCartDiscounts',
        'expiration',
        'limitByLocation',
        'limitByShipping',
        'limitTotalUses',
        'limitUsesPerCustomer',
        'minimumPurchase',
        'maxTotalUses',
        'maxUsesPerCustomer',
        'allowedLocations',
        'allowedShippingMethodIds',
    ];

    protected $casts = [
        'maxTotalUses'             => 'integer',
        'maxUsesPerCustomer'       => 'integer',
        'allowedLocations'         => 'array',
        'allowedShippingMethodIds' => 'array',
        'appliesToCategories'  => 'boolean',
        'appliesToProducts'    => 'boolean',
        'enabled'              => 'boolean',
        'excludeCartDiscounts' => 'boolean',
        'limitByLocation'      => 'boolean',
        'limitByShipping'      => 'boolean',
        'limitTotalUses'       => 'boolean',
        'limitUsesPerCustomer' => 'boolean',
    ];
}
