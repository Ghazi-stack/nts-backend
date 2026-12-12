<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * The store's one FedEx account (tenant table fedex_accounts, one row per
 * store_id = stores.legacy_store_id). Every zone's FedEx method quotes with
 * these credentials; each zone keeps its own settings in
 * fedex_configurations.
 *
 * activation_snapshot / snapshot_fingerprint: the zones whose FedEx method
 * was enabled at the last global disconnect, and the account they belong to.
 * Internal only: never returned by the API.
 */
class FedexAccount extends Model
{
    protected $connection = 'tenant';

    protected $table = 'fedex_accounts';

    /** Credential columns, shared with fedex_configurations. */
    public const CREDENTIAL_COLUMNS = ['client_id', 'client_secret', 'account_number', 'api_base_url', 'ws_key', 'ws_password', 'meter_number'];

    public const DEFAULT_API_BASE_URL = 'https://apis-sandbox.fedex.com';

    protected $fillable = [
        'store_id', 'client_id', 'client_secret', 'account_number', 'api_base_url',
        'ws_key', 'ws_password', 'meter_number', 'is_connected',
        'connected_at', 'disconnected_at', 'activation_snapshot', 'snapshot_fingerprint',
    ];

    protected $casts = [
        'is_connected' => 'boolean',
        'activation_snapshot' => 'array',
        'connected_at' => 'datetime',
        'disconnected_at' => 'datetime',
    ];

    protected $hidden = ['client_secret', 'ws_password', 'activation_snapshot', 'snapshot_fingerprint'];

    public function setClientSecretAttribute($value): void
    {
        $this->attributes['client_secret'] = $value === null || $value === '' ? null : Crypt::encryptString((string) $value);
    }

    public function getClientSecretAttribute($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return $value;
        }
    }

    public function setWsPasswordAttribute($value): void
    {
        $this->attributes['ws_password'] = $value ? Crypt::encryptString((string) $value) : null;
    }

    public function getWsPasswordAttribute($value): ?string
    {
        if (!$value) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (\Throwable $e) {
            return $value;
        }
    }

    public function hasCredentials(): bool
    {
        return filled($this->client_id) && filled($this->client_secret) && filled($this->account_number);
    }

    /**
     * Identity of the FedEx account (not of the secret): replacing the
     * account changes it; rotating the secret of the same account does not.
     */
    public static function fingerprintOf(?string $apiBaseUrl, ?string $clientId, ?string $accountNumber): string
    {
        return hash('sha256', implode('|', [
            rtrim(strtolower(trim((string) ($apiBaseUrl ?: self::DEFAULT_API_BASE_URL))), '/'),
            trim((string) $clientId),
            trim((string) $accountNumber),
        ]));
    }

    public function fingerprint(): string
    {
        return self::fingerprintOf($this->api_base_url, $this->client_id, $this->account_number);
    }

    /**
     * An unsaved FedexConfiguration carrying these credentials, for the
     * auth / rate services (account-level calls such as verification).
     */
    public function asConfiguration(): FedexConfiguration
    {
        $config = new FedexConfiguration();
        $config->setConnection($this->getConnectionName());
        foreach (['client_id', 'account_number', 'api_base_url', 'ws_key', 'meter_number'] as $column) {
            $config->setAttribute($column, $this->{$column});
        }
        $config->setAttribute('api_base_url', $this->api_base_url ?: self::DEFAULT_API_BASE_URL);
        $config->setAttribute('client_secret', (string) $this->client_secret);
        if ($this->ws_password) {
            $config->setAttribute('ws_password', $this->ws_password);
        }
        $config->setAttribute('is_connected', (bool) $this->is_connected);

        return $config;
    }
}
