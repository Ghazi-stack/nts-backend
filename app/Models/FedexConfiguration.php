<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class FedexConfiguration extends Model
{
    use HasFactory;
    protected $connection = 'tenant';

    protected $fillable = ['shipping_method_id','client_id','client_secret','account_number','api_base_url','ws_key','ws_password','meter_number','display_name','dropoff_type','packaging_type','packing_method','rate_type','include_package_value','destination_type','enabled_services','is_connected'];

    protected $casts = ['enabled_services'=>'array','include_package_value'=>'boolean','is_connected'=>'boolean'];
    protected $hidden = ['ws_password'];

    public function setClientSecretAttribute($value) { $this->attributes['client_secret'] = $value === null ? null : Crypt::encryptString($value); }
    public function getClientSecretAttribute($value) { if ($account = $this->globalAccount()) return $account->client_secret; if ($value === null) return null; try { return Crypt::decryptString($value); } catch (\Exception $e) { return $value; } }
    public function setWsPasswordAttribute($value) { if ($value) $this->attributes['ws_password'] = Crypt::encryptString($value); }
    public function getWsPasswordAttribute($value) { if ($account = $this->globalAccount()) return $account->ws_password; if (!$value) return null; try { return Crypt::decryptString($value); } catch (\Exception $e) { return $value; } }

    /*
     * One FedEx account per store: when the store has one (fedex_accounts),
     * the credentials and the connection state of every zone's configuration
     * are the account's. The zone keeps its own settings (services,
     * packaging, rate type, ...). A tenant not migrated yet (no
     * fedex_accounts table) keeps using the zone's own credentials.
     */
    public function getClientIdAttribute($value) { return $this->accountValue('client_id', $value); }
    public function getAccountNumberAttribute($value) { return $this->accountValue('account_number', $value); }
    public function getApiBaseUrlAttribute($value) { return $this->accountValue('api_base_url', $value); }
    public function getWsKeyAttribute($value) { return $this->accountValue('ws_key', $value); }
    public function getMeterNumberAttribute($value) { return $this->accountValue('meter_number', $value); }
    public function getIsConnectedAttribute($value) { $account = $this->globalAccount(); return $account ? (bool) $account->is_connected : (bool) $value; }

    /**
     * The client secret is never serialized (API responses, zone lists);
     * the key stays for compatibility. Services read it with ->client_secret.
     */
    public function toArray()
    {
        $data = parent::toArray();
        if (array_key_exists('client_secret', $data)) {
            $data['client_secret'] = null;
        }

        return $data;
    }

    /** The store's global FedEx account, when this configuration belongs to a store that has one. */
    public function globalAccount(): ?FedexAccount
    {
        $methodId = $this->attributes['shipping_method_id'] ?? null;

        return $methodId ? app(\App\Services\FedEx\FedexAccountService::class)->forMethodId((int) $methodId) : null;
    }

    private function accountValue(string $column, $value)
    {
        $account = $this->globalAccount();

        return $account ? $account->{$column} : $value;
    }

    /**
     * Settings of a zone that has not saved its own yet: the column defaults
     * of fedex_configurations, with no delivery service selected.
     */
    public const DEFAULT_SETTINGS = [
        'display_name' => 'FedEx',
        'dropoff_type' => 'DROPOFF_AT_FEDEX_LOCATION',
        'packaging_type' => 'YOUR_PACKAGING',
        'packing_method' => 'ALL_IN_ONE',
        'rate_type' => 'LIST',
        'include_package_value' => true,
        'destination_type' => 'COMMERCIAL',
        'enabled_services' => '[]',
    ];

    /**
     * The default configuration of a FedEx method without a saved one. Never
     * saved: it has the attributes of a stored row (same order), so it
     * serializes exactly like one, with id and timestamps null. Credentials
     * and connection state come from the store's global account (accessors);
     * $connected applies only to a tenant without fedex_accounts.
     */
    public static function defaultsFor(ShippingMethod $method, bool $connected = false): self
    {
        $config = new self();
        $config->setConnection($method->getConnectionName());
        $config->setRawAttributes([
            'id' => null,
            'shipping_method_id' => $method->id,
            'client_id' => null,
            'client_secret' => null,
            'account_number' => null,
            'api_base_url' => FedexAccount::DEFAULT_API_BASE_URL,
            'ws_key' => null,
            'ws_password' => null,
            'meter_number' => null,
        ] + self::DEFAULT_SETTINGS + [
            'is_connected' => $connected,
            'created_at' => null,
            'updated_at' => null,
        ]);

        return $config;
    }

    public function shippingMethod() { return $this->belongsTo(ShippingMethod::class); }
    public function quoteLogs() { return $this->hasMany(FedexQuoteLog::class, 'fedex_configuration_id'); }

    public static function validPickupTypes(): array
    {
        return [
            'USE_SCHEDULED_PICKUP'      => 'Use Scheduled Pickup',
            'CONTACT_FEDEX_TO_SCHEDULE' => 'Contact FedEx to Schedule',
            'DROPOFF_AT_FEDEX_LOCATION' => 'Dropoff at FedEx Location',
        ];
    }

    public static function allServiceCodes(): array
    {
        return [
            'EUROPE_FIRST_INTERNATIONAL_PRIORITY'=>'Europe First International Priority','FEDEX_1_DAY_FREIGHT'=>'FedEx 1 Day Freight',
            'FEDEX_2_DAY'=>'FedEx 2 Day','FEDEX_2_DAY_FREIGHT'=>'FedEx 2 Day Freight','FEDEX_3_DAY_FREIGHT'=>'FedEx 3 Day Freight',
            'FEDEX_EXPRESS_SAVER'=>'FedEx Express Saver','FEDEX_GROUND'=>'FedEx Ground','FIRST_OVERNIGHT'=>'First Overnight',
            'GROUND_HOME_DELIVERY'=>'Ground Home Delivery','INTERNATIONAL_ECONOMY'=>'International Economy',
            'INTERNATIONAL_ECONOMY_FREIGHT'=>'International Economy Freight','INTERNATIONAL_FIRST'=>'International First',
            'INTERNATIONAL_PRIORITY'=>'International Priority','INTERNATIONAL_PRIORITY_FREIGHT'=>'International Priority Freight',
            'PRIORITY_OVERNIGHT'=>'Priority Overnight','STANDARD_OVERNIGHT'=>'Standard Overnight',
            'SMART_POST'=>'FedEx Ground Economy','FEDEX_REGIONAL_ECONOMY'=>'FedEx Regional Economy',
        ];
    }

    public function getEnabledServiceLabels(): array
    {
        $all = self::allServiceCodes(); $labels = [];
        foreach ($this->enabled_services ?? [] as $code) { if (isset($all[$code])) $labels[$code] = $all[$code]; }
        return $labels;
    }

    public function isServiceEnabled(string $serviceCode): bool { return in_array($serviceCode, $this->enabled_services ?? []); }
}
