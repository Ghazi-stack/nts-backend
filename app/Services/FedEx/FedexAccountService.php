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
 * Connect (save-config with credentials, connect-account, test-connection):
 * is_connected becomes true only after FedEx verifies the credentials;
 * unverified credentials are never saved as connected.
 *
 * Disconnect: the FedEx methods enabled at that moment are recorded (the
 * activation snapshot, tied to the account's identity), every FedEx method
 * of the store is disabled, and all stored credentials are cleared (the
 * account row stays). Reconnect with fresh credentials: only after FedEx
 * verifies them, the recorded methods are enabled again (same account) and
 * the snapshot is cleared. A different account never inherits it.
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
     * Connect / reconnect: the one path that sets is_connected. The
     * credentials sent (merged over the stored ones) are verified with FedEx
     * (FedExRateService::testConnection, a fresh OAuth token) before anything
     * is saved; no database change while waiting for FedEx. On success, in one
     * transaction, the credentials are stored on the store's account, it is
     * marked connected, the FedEx methods recorded at the last disconnect are
     * enabled again (same account, or an account that had no credentials) and
     * the snapshot is cleared; the zones' obsolete own credentials are removed.
     * On failure (rejected, timeout, incomplete) the credentials sent are not
     * saved, nothing is enabled, and the account is not marked connected.
     * Unchanged credentials of a connected account need no new verification.
     *
     * @param array<string, mixed> $credentials FedexAccount::CREDENTIAL_COLUMNS values
     * @return array{success: bool, message: string, restoredMethodIds: list<int>}
     */
    public function connect(int $storeId, array $credentials = []): array
    {
        $credentials = array_filter(
            array_intersect_key($credentials, array_flip(FedexAccount::CREDENTIAL_COLUMNS)),
            fn ($value) => $value !== null && $value !== ''
        );

        $stored = FedexAccount::query()->where('store_id', $storeId)->first();
        $storedFingerprint = $stored?->fingerprint();
        $storedSecret = (string) $stored?->client_secret;

        $candidate = $stored ? $stored->replicate() : new FedexAccount(['store_id' => $storeId]);
        $candidate->fill($credentials);
        if (!$candidate->hasCredentials()) {
            return $this->failure('Enter the FedEx Client ID, Client Secret and Account Number to connect.');
        }

        // Credentials sent again unchanged (a settings save) need no new
        // verification; test-connection (nothing sent) always verifies.
        $unchanged = $credentials !== [] && $stored && $stored->is_connected;
        foreach ($credentials as $column => $value) {
            $unchanged = $unchanged && (string) $stored->{$column} === (string) $value;
        }
        if ($unchanged) {
            return ['success' => true, 'message' => 'Successfully connected to FedEx API.', 'restoredMethodIds' => []];
        }

        $verifying = $candidate->asConfiguration();
        $auth = app(FedExAuthService::class);
        try {
            $auth->clearToken($verifying);
            $result = app(FedExRateService::class)->testConnection($verifying);
        } catch (\Throwable $e) {
            // Never log the credentials: only that the verification failed.
            Log::warning('FedEx account verification failed.', ['store_id' => $storeId, 'error' => class_basename($e)]);
            $result = ['success' => false];
        }
        $verified = (bool) ($result['success'] ?? false);
        $message = (string) ($result['message'] ?? '') ?: 'Failed to connect. Please verify your credentials.';

        $restored = DB::connection('tenant')->transaction(function () use ($storeId, $credentials, $verified, $storedFingerprint, $storedSecret, $candidate) {
            $locked = FedexAccount::query()->where('store_id', $storeId)->lockForUpdate()->first();

            // The stored credentials changed while FedEx was verifying.
            if ($locked?->fingerprint() !== $storedFingerprint || (string) $locked?->client_secret !== $storedSecret) {
                return null;
            }

            if (!$verified) {
                // The stored credentials themselves were rejected: no longer connected.
                if ($locked && $credentials === [] && $locked->is_connected) {
                    $locked->update(['is_connected' => false]);
                }

                return null;
            }

            $account = $locked ?? new FedexAccount(['store_id' => $storeId]);
            $account->fill($credentials);
            if (!$account->api_base_url) {
                $account->api_base_url = FedexAccount::DEFAULT_API_BASE_URL;
            }

            $restoredIds = [];
            $snapshot = $account->activation_snapshot;
            $snapshotOwner = $account->snapshot_fingerprint;
            if (is_array($snapshot) && ($snapshotOwner === null || $snapshotOwner === $candidate->fingerprint())) {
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

            $account->fill([
                'is_connected' => true,
                'connected_at' => now(),
                'disconnected_at' => null,
                'activation_snapshot' => null,
                'snapshot_fingerprint' => null,
            ])->save();

            // The global account is verified: the zones' own credential
            // copies are obsolete. Their settings stay.
            $this->clearZoneCredentials($storeId);

            return $restoredIds;
        });

        $this->forget();

        if ($restored === null) {
            return $this->failure($verified ? 'The FedEx credentials changed during verification. Please try again.' : $message);
        }

        return ['success' => true, 'message' => (string) ($result['message'] ?? 'Successfully connected to FedEx API.'), 'restoredMethodIds' => $restored];
    }

    /** Verifies the stored credentials (test-connection, reconnect). */
    public function verifyAndConnect(int $storeId): array
    {
        return $this->connect($storeId);
    }

    /**
     * Global disconnect, in one transaction:
     * - records which FedEx methods are enabled (the activation snapshot),
     *   or, when a snapshot already exists (a repeated disconnect), adds the
     *   methods an administrator enabled since to it;
     * - disables every FedEx method of the store (zone settings are kept);
     * - clears every stored credential (account and zones) and marks the
     *   account not connected. The account row itself is kept.
     * The cached OAuth token of the old credentials is removed. The merchant
     * enters fresh credentials to connect again.
     *
     * @return array{success: bool, message: string, disabledMethodIds: list<int>}
     */
    public function disconnect(int $storeId): array
    {
        $outcome = DB::connection('tenant')->transaction(function () use ($storeId) {
            $locked = FedexAccount::query()->where('store_id', $storeId)->lockForUpdate()->first()
                ?? new FedexAccount(['store_id' => $storeId]);
            $previous = $locked->exists && $locked->hasCredentials() ? $locked->asConfiguration() : null;

            $fedexMethods = ShippingMethod::query()
                ->where('store_id', $storeId)
                ->where('method_type', 'fedex_realtime');
            $enabled = (clone $fedexMethods)->where('is_active', true)->lockForUpdate()
                ->pluck('id')->map(fn ($id) => (int) $id)->all();

            if (!is_array($locked->activation_snapshot)) {
                $locked->activation_snapshot = ['methodIds' => $enabled];
                // The account these activations belong to; none when it had
                // no credentials (then any verified account restores them).
                $locked->snapshot_fingerprint = $locked->hasCredentials() ? $locked->fingerprint() : null;
            } elseif ($enabled !== []) {
                // Disconnected again: zones an administrator enabled since the
                // first disconnect are disabled too, but their choice is kept
                // for the reconnect (the recorded zones stay recorded).
                $locked->activation_snapshot = ['methodIds' => array_values(array_unique(array_merge(
                    array_map('intval', (array) ($locked->activation_snapshot['methodIds'] ?? [])),
                    $enabled
                )))];
            }

            $locked->fill(array_fill_keys(FedexAccount::CREDENTIAL_COLUMNS, null));
            $locked->is_connected = false;
            $locked->disconnected_at = $locked->disconnected_at ?? now();
            $locked->save();

            if ($enabled !== []) {
                (clone $fedexMethods)->whereIn('id', $enabled)->update(['is_active' => false, 'updated_at' => now()]);
            }

            $this->clearZoneCredentials($storeId);

            return ['previous' => $previous, 'disabled' => $enabled];
        });

        if ($outcome['previous']) {
            app(FedExAuthService::class)->clearToken($outcome['previous']);
        }
        $this->forget();

        return ['success' => true, 'message' => 'FedEx disconnected successfully.', 'disabledMethodIds' => $outcome['disabled']];
    }

    /** Removes the zones' own credential copies (their settings stay). */
    private function clearZoneCredentials(int $storeId): void
    {
        $columns = $this->zoneCredentialColumns();
        if ($columns === []) {
            return;
        }

        FedexConfiguration::query()
            ->whereIn('shipping_method_id', ShippingMethod::query()->where('store_id', $storeId)->select('id'))
            ->where(function ($query) use ($columns) {
                foreach ($columns as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->update(array_fill_keys($columns, null));
    }

    /** @return array{success: false, message: string, restoredMethodIds: list<int>} */
    private function failure(string $message): array
    {
        return ['success' => false, 'message' => $message, 'restoredMethodIds' => []];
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
