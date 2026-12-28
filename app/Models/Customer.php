<?php

namespace App\Models;

use App\Models\User;
use App\Models\Store;
use App\Models\CustomerAddress;
use App\Models\BillingInformation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Customer extends Model
{
    use HasFactory;
    protected $connection = 'tenant';
    protected $fillable = [
        'store_id',
        'first_name',
        'last_name',
        'name',
        'company_name',
        'email',
        'customer_group',
        'phone',
        'address',
        // Existing columns that registration/checkout already pass to
        // create(); without them city, zip and line 2 were silently dropped.
        'address_line_2',
        'city',
        'zip',
        'store_credit',
        'receive_review_emails',
        'force_password_reset',
        'tax_exempt_code',
        'password',
        'country',
        'state',
        'user_type',
        // New
        'analytics',
        'functional',
        'targeting',
        'notes',
    ];

    protected $casts = [
        'receive_review_emails' => 'boolean',
        'force_password_reset'  => 'boolean',
    ];
    protected static function booted(): void
    {
        // A group name given anywhere (add/edit, import, Add order) is also
        // a group in Customers > Customer Groups.
        static::saved(function (Customer $customer) {
            if (($customer->wasRecentlyCreated || $customer->wasChanged('customer_group'))
                && trim((string) $customer->customer_group) !== '') {
                \App\Services\Customers\CustomerGroups::ensure((int) $customer->store_id, $customer->customer_group);
            }
        });
    }

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
    public function user()
    {
        // Dashboard requests authenticate against central users, but this
        // relationship always targets the tenant commerce user linked to the
        // tenant customer. Do not let User::getConnectionName() redirect it.
        $user = (new User())->setConnection('tenant');

        return $this->newHasOne(
            $user->newQuery(),
            $this,
            $user->qualifyColumn('customer_id'),
            $this->getKeyName()
        );
    }

    public function orders()
    {
        return $this->hasMany(Order::class, 'customer_id');
    }
    public function billingInformations()
    {
        return $this->hasMany(BillingInformation::class);
    }
    public function addresses()
    {
        return $this->hasMany(CustomerAddress::class);
    }
}
