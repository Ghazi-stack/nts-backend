<?php

namespace App\Services\FedEx;

use App\Models\FedexAccount;
use App\Models\FedexConfiguration;
use App\Models\ShippingMethod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The store's one global FedEx account.
 *
 * Every zone's FedEx method quotes with the account's credentials (see
 * FedexConfiguration's credential accessors); each zone keeps its own
 * settings. A zone's FedEx method is enabled with its own is_active.
 *
 * Disconnect: the FedEx methods enabled at that moment are recorded (the
 * activation snapshot, tied to the account's identity), then every FedEx
 * method of the store is disabled. Reconnect: only after FedEx verifies the
 * credentials, the recorded methods of the same account are enabled again
 * and the snapshot is cleared. A different account never inherits it.
 *
 * Every query is scoped to one store (stores.legacy_store_id) in the current
 * tenant database. Scoped per request (AppServiceProvider): the lookups are
 * remembered for the request only.
 */
class FedexAccountService
{
    /** @var array<string, bool> */
    private array $tableExists = [];

    /** @var array<string, FedexAccount|null> */
    private array $accounts = [];

    /** @var array<string, int|null> */
    private array $methodStores = [];

    /**
     * The zone credential columns cleared once the account is verified:
     * the nullable ones present in this tenant schema (api_base_url keeps
     * its value; it is not a secret and may be NOT NULL).
     *
     * @return list<string>
     */
    private function zoneCredentialColumns(): array
    {
        $schema = Schema::connection('tenant');

        return array_values(array_filter(
            ['client_id', 'client_secret', 'account_number', 'ws_key', 'ws_password', 'meter_number'],
            fn ($column) => $schema->hasColumn('fedex_configurations', $column)
        ));
    }

    /** False until the tenant migration created fedex_accounts. */
    public function available(): bool
    {
        $database = $this->database();

        return $this->tableExists[$database] ??= Schema::connection('tenant')->hasTable('fedex_accounts');
    }

    public function forStore(?int $storeId): ?FedexAccount
    {
        if (!$storeId || !$this->available()) {
            return null;
        }

        $key = $this->database() . '|' . $storeId;
        if (!array_key_exists($key, $this->accounts)) {
            $this->accounts[$key] = FedexAccount::query()->where('store_id', $storeId)->first();
        }

        return $this->accounts[$key];
    }

    /** The account of the store that owns this shipping method. */
    public function forMethodId(?int $methodId): ?FedexAccount
    {
        if (!$methodId || !$this->available()) {
            return null;
        }

        $key = $this->database() . '|' . $methodId;
        if (!array_key_exists($key, $this->methodStores)) {
            $storeId = ShippingMethod::query()->whereKey($methodId)->value('store_id');
            $this->methodStores[$key] = $storeId !== null ? (int) $storeId : null;
        }

        return $this->forStore($this->methodStores[$key]);
    }

    /**
     * The store's account, created empty and disconnected when missing
     * (provisioning). An existing account is never changed.
     */
    public function ensureAccount(int $storeId, array $columns = []): ?FedexAccount
    {
        if (!$this->available()) {
            return null;
        }

        $columns = array_intersect_key($columns, array_flip(FedexAccount::CREDENTIAL_COLUMNS));
        $account = FedexAccount::query()->firstOrCreate(['store_id' => $storeId], $columns + [
            'api_base_url' => $columns['api_base_url'] ?? FedexAccount::DEFAULT_API_BASE_URL,
            'is_connected' => false,
        ]);
        $this->forget();

        return $account;
    }

    /**
     * Saves credentials sent with a FedEx configuration onto the store's
     * account (creating it on the first save). New or changed credentials
     * are not connected until FedEx verifies them (verifyAndConnect()); no
     * rate is requested meanwhile. A different account (identity) keeps the
     * earlier activation snapshot only until a reconnect, which never
     * restores it.
     */
    public function saveCredentials(int $storeId, array $columns): FedexAccount
    {
        $columns = array_intersect_key($columns, array_flip(FedexAccount::CREDENTIAL_COLUMNS));

        $account = DB::connection('tenant')->transaction(function () use ($storeId, $columns) {
            $account = FedexAccount::query()->where('store_id', $storeId)->lockForUpdate()->first();

            if (!$account) {
                return FedexAccount::create($columns + [
                    'store_id' => $storeId,
                    'api_base_url' => $columns['api_base_url'] ?? FedexAccount::DEFAULT_API_BASE_URL,
                    'is_connected' => false,
                ]);
            }

            $previous = $account->asConfiguration();
            $previousFingerprint = $account->fingerprint();
            $previousSecret = (string) $account->client_secret;
            $account->fill($columns);
            if ($account->isDirty()) {
                if ($account->fingerprint() !== $previousFingerprint || (string) $account->client_secret !== $previousSecret) {
                    // Unverified credentials: connected again only after verification.
                    $account->is_connected = false;
                }
                $account->save();
                // The cached token belongs to the previous credentials.
                app(FedExAuthService::class)->clearToken($previous);
            }

            return $account;
        });

        $this->forget();

        return $account;
    }

    /**
     * Connect / reconnect: FedEx verifies the credentials first (no database
     * change while waiting for FedEx). On success, in one transaction, the
     * account is marked connected, the FedEx methods enabled before the last
     * disconnect of this same account are enabled again, the snapshot is
     * cleared, and the zones' obsolete own credentials are removed. On
     * failure the account is not connected and nothing is restored.
     *
     * @return array{success: bool, message: string, restoredMethodIds: list<int>}
     */
    public function verifyAndConnect(int $storeId): array
    {
        $account = FedexAccount::query()->where('store_id', $storeId)->first();
        if (!$account || !$account->hasCredentials()) {
            return ['success' => false, 'message' => 'No FedEx account is configured for this store.', 'restoredMethodIds' => []];
        }

        $verified = $account->asConfiguration();
        $verifiedFingerprint = $account->fingerprint();
        $verifiedSecret = (string) $account->client_secret;

        app(FedExAuthService::class)->clearToken($verified);
        $result = app(FedExRateService::class)->testConnection($verified);
        $success = (bool) ($result['success'] ?? false);

        $restored = DB::connection('tenant')->transaction(function () use ($storeId, $success, $verifiedFingerprint, $verifiedSecret) {
            $locked = FedexAccount::query()->where('store_id', $storeId)->lockForUpdate()->first();
            if (!$locked) {
                return null;
            }

            // Credentials changed while FedEx was verifying the old ones.
            $sameCredentials = $locked->fingerprint() === $verifiedFingerprint
                && (string) $locked->client_secret === $verifiedSecret;

            if (!$success || !$sameCredentials) {
                $locked->update(['is_connected' => false]);

                return null;
            }

            $restoredIds = [];
            $snapshot = $locked->activation_snapshot;
            if (is_array($snapshot) && $locked->snapshot_fingerprint === $verifiedFingerprint) {
                $ids = array_values(array_filter(array_map('intval', (array) ($snapshot['methodIds'] ?? []))));
                if ($ids !== []) {
                    $restoredIds = ShippingMethod::query()
                        ->where('store_id', $storeId)
                        ->where('method_type', 'fedex_realtime')
                        ->whereIn('id', $ids)
                        ->pluck('id')->map(fn ($id) => (int) $id)->all();
                    if ($restoredIds !== []) {
                        ShippingMethod::query()->whereIn('id', $restoredIds)->update(['is_active' => true, 'updated_at' => now()]);
                    }
                }
            } elseif (is_array($snapshot)) {
                Log::info('FedEx account replaced: zone activations of the previous account were not restored.', [
                    'store_id' => $storeId,
                ]);
            }

            $locked->update([
                'is_connected' => true,
                'connected_at' => now(),
                'disconnected_at' => null,
                'activation_snapshot' => null,
                'snapshot_fingerprint' => null,
            ]);

            // The global account is verified: the zones' own credential
            // copies are obsolete. Their settings stay.
            FedexConfiguration::query()
                ->whereIn('shipping_method_id', ShippingMethod::query()->where('store_id', $storeId)->select('id'))
                ->update(array_fill_keys($this->zoneCredentialColumns(), null));

            return $restoredIds;
        });

        $this->forget();

        if ($restored === null) {
            return [
                'success' => false,
                'message' => $success ? 'The FedEx credentials changed during verification. Please try again.' : (string) ($result['message'] ?? 'Failed to connect. Please verify your credentials.'),
                'restoredMethodIds' => [],
            ];
        }

        return ['success' => true, 'message' => (string) ($result['message'] ?? 'Successfully connected to FedEx API.'), 'restoredMethodIds' => $restored];
    }

    /**
     * Global disconnect: records which FedEx methods are enabled, then
     * disables every FedEx method of the store and disconnects the account,
     * in one transaction. Disconnecting an account that is not connected
     * (already disconnected, or never verified) changes nothing: the first
     * snapshot, any change made since, and the zones' is_active are kept.
     *
     * @return array{success: bool, message: string, disabledMethodIds: list<int>}
     */
    public function disconnect(int $storeId): array
    {
        $outcome = DB::connection('tenant')->transaction(function () use ($storeId) {
            $locked = FedexAccount::query()->where('store_id', $storeId)->lockForUpdate()->first();
            if (!$locked) {
                return ['account' => null, 'disabled' => []];
            }

            if (!$locked->is_connected) {
                return ['account' => $locked, 'disabled' => []];
            }

            $fedexMethods = ShippingMethod::query()
                ->where('store_id', $storeId)
                ->where('method_type', 'fedex_realtime');
            $enabled = (clone $fedexMethods)->where('is_active', true)->lockForUpdate()
                ->pluck('id')->map(fn ($id) => (int) $id)->all();

            $locked->update([
                'is_connected' => false,
                'disconnected_at' => now(),
                'activation_snapshot' => ['methodIds' => $enabled],
                'snapshot_fingerprint' => $locked->fingerprint(),
            ]);

            if ($enabled !== []) {
                (clone $fedexMethods)->whereIn('id', $enabled)->update(['is_active' => false, 'updated_at' => now()]);
            }

            return ['account' => $locked, 'disabled' => $enabled];
        });

        if ($outcome['account']) {
            app(FedExAuthService::class)->clearToken($outcome['account']->asConfiguration());
        }
        $this->forget();

        return ['success' => true, 'message' => 'FedEx disconnected successfully.', 'disabledMethodIds' => $outcome['disabled']];
    }

    /**
     * An administrator enabled or disabled a FedEx method while the account
     * is disconnected: their choice stands, so the method is left out of the
     * snapshot (a reconnect neither re-enables nor disables it).
     */
    public function forgetSnapshotMethod(ShippingMethod $method): void
    {
        if ($method->method_type !== 'fedex_realtime' || !$method->store_id) {
            return;
        }

        $this->forgetSnapshotMethodIds((int) $method->store_id, [(int) $method->id]);
    }

    /**
     * Removes these method IDs from the store's activation snapshot (methods
     * deleted with their zone, or changed by an administrator while
     * disconnected). Other entries and the account itself are unchanged.
     *
     * @param iterable<int> $methodIds
     */
    public function forgetSnapshotMethodIds(int $storeId, iterable $methodIds): void
    {
        $remove = collect($methodIds)->map(fn ($id) => (int) $id)->all();
        if ($remove === [] || !$this->available()) {
            return;
        }

        DB::connection('tenant')->transaction(function () use ($storeId, $remove) {
            $account = FedexAccount::query()->where('store_id', $storeId)->lockForUpdate()->first();
            if (!$account || !is_array($account->activation_snapshot)) {
                return;
            }

            $ids = array_map('intval', (array) ($account->activation_snapshot['methodIds'] ?? []));
            $kept = array_values(array_diff($ids, $remove));
            if ($kept !== $ids) {
                $account->update(['activation_snapshot' => ['methodIds' => $kept]]);
            }
        });

        $this->forget();
    }

    public function forget(): void
    {
        $this->accounts = [];
    }

    private function database(): string
    {
        return (string) DB::connection('tenant')->getDatabaseName();
    }
}
