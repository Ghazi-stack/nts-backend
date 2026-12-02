<?php

namespace App\Console\Commands;

use App\Services\TenantCredentialResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Brings existing Stripe connection records to one record per store and
 * currency, in both owning tables:
 *
 * - tenant store_stripe_currency_connections (store_id = tenant store ID)
 * - central stripe_currency_accounts (store_id = the same store ID)
 *
 * The store ID is stores.legacy_store_id. Run the central migration
 * 2026_12_02_000001 (re-keys stripe_currency_accounts to it) first.
 *
 * The record kept for a currency is the one for the account that the
 * store's tenant connection holds verified OAuth credentials for. Age is
 * never used. Disconnected (closed) records are removed, as disconnect now
 * does. Anything that cannot be decided from those facts is reported for
 * manual review and left untouched. Payments keep their own account
 * snapshot; payments, orders, refunds and webhook events are never changed.
 *
 * Run `stripe:repair-store-ids` first so tenant rows carry the right store ID.
 * Dry run by default.
 */
class RepairStripeCurrencyConnections extends Command
{
    protected $signature = 'stripe:repair-currency-connections
                            {--store-hash= : Only this store (store_hash)}
                            {--apply : Apply the reported deletions/reactivations (default is a dry run)}';

    protected $description = 'Report and remove duplicate or disconnected Stripe currency connection records';

    public function handle(TenantCredentialResolver $tenantResolver): int
    {
        $apply = (bool) $this->option('apply');
        $central = DB::connection('central');

        if (!Schema::connection('central')->hasTable('stripe_currency_accounts')) {
            $this->warn('Central stripe_currency_accounts does not exist; nothing to repair.');

            return self::SUCCESS;
        }

        $stores = $central->table('stores')
            ->where('provisioning_status', 'active')
            ->whereNotNull('store_hash')
            ->when($this->option('store-hash'), fn ($query, $hash) => $query->where('store_hash', $hash))
            ->orderBy('id')
            ->get();

        $this->info($apply ? 'Applying repairs.' : 'Dry run: nothing will be written (use --apply).');
        $failures = 0;
        $changes = 0;

        foreach ($stores as $store) {
            try {
                $tenantResolver->connectByStoreHash($store->store_hash);
                if (!Schema::connection('tenant')->hasTable('store_stripe_currency_connections')) {
                    continue;
                }

                $tenantStoreId = app(\App\Services\StoreIdentity::class)->storeId($store);
                if ($tenantStoreId === null) {
                    $this->warn("Store {$store->store_hash}: no store ID (legacy_store_id); skipped.");
                    continue;
                }
                $tenant = DB::connection('tenant');

                $tenantRows = $tenant->table('store_stripe_currency_connections')
                    ->where('store_id', $tenantStoreId)->get()
                    ->keyBy(fn ($row) => strtoupper((string) $row->currency));
                $centralRows = $central->table('stripe_currency_accounts')
                    ->where('store_id', $tenantStoreId)->orderBy('id')->get()
                    ->groupBy(fn ($row) => strtoupper((string) $row->currency));

                $currencies = $tenantRows->keys()->merge($centralRows->keys())->unique()->sort()->values();

                foreach ($currencies as $currency) {
                    $plan = $this->plan($tenantRows->get($currency), $centralRows->get($currency, collect()));
                    if ($plan['action'] === 'none') {
                        continue;
                    }

                    if ($apply && $plan['action'] !== 'manual_review') {
                        $this->applyPlan($plan);
                    }
                    if ($plan['action'] !== 'manual_review') {
                        $changes++;
                    }

                    $this->line(json_encode([
                        'storeHash' => $store->store_hash,
                        'storeId' => $tenantStoreId,
                        'currency' => $currency,
                        'action' => $plan['action'],
                        'reason' => $plan['reason'],
                        'keepCentralRowId' => $plan['keepCentralId'],
                        'deleteCentralRowIds' => $plan['deleteCentralIds'],
                        'reactivateCentralRowId' => $plan['reactivateCentralId'],
                        'deleteTenantRowId' => $plan['deleteTenantId'],
                        'applied' => $apply && $plan['action'] !== 'manual_review',
                    ], JSON_UNESCAPED_SLASHES));
                }
            } catch (Throwable $e) {
                $failures++;
                $this->error("Store {$store->store_hash}: " . get_class($e));
                Log::warning('Stripe currency connection repair failed', [
                    'store_hash' => $store->store_hash,
                    'exception_type' => get_class($e),
                ]);
            } finally {
                try {
                    $tenantResolver->disconnect();
                } catch (Throwable) {
                }
            }
        }

        $this->comment(($apply ? 'Records changed for ' : 'Currencies --apply would change: ') . $changes . '.');

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @return array{action: string, reason: string, keepCentralId: ?int, deleteCentralIds: array<int>, reactivateCentralId: ?int, deleteTenantId: ?int}
     */
    private function plan(?object $tenantRow, $centralRows): array
    {
        $plan = [
            'action' => 'none', 'reason' => 'One consistent record.', 'keepCentralId' => null,
            'deleteCentralIds' => [], 'reactivateCentralId' => null, 'deleteTenantId' => null,
        ];

        $liveAccount = $tenantRow ? $this->verifiedAccount($tenantRow) : null;

        // No live tenant connection: every record for the currency is closed.
        if (!$liveAccount) {
            if ($tenantRow && (bool) $tenantRow->is_connected) {
                return array_merge($plan, [
                    'action' => 'manual_review',
                    'reason' => 'The tenant connection is marked connected but its credentials are missing, unreadable or do not match its account.',
                ]);
            }
            if (!$tenantRow && $centralRows->contains(fn ($row) => (bool) $row->is_active)) {
                return array_merge($plan, [
                    'action' => 'manual_review',
                    'reason' => 'Active central record without a tenant connection for this store ID. Run stripe:repair-store-ids first, then review.',
                ]);
            }
            if (!$tenantRow && $centralRows->isEmpty()) {
                return $plan;
            }

            return array_merge($plan, [
                'action' => 'remove_disconnected',
                'reason' => 'Disconnected connection records (no verified OAuth credentials) are removed, as disconnect now does.',
                'deleteCentralIds' => $centralRows->pluck('id')->map(fn ($id) => (int) $id)->all(),
                'deleteTenantId' => $tenantRow ? (int) $tenantRow->id : null,
            ]);
        }

        $match = $centralRows->first(fn ($row) => hash_equals((string) $row->stripe_account_id, $liveAccount));
        if (!$match) {
            return array_merge($plan, [
                'action' => 'manual_review',
                'reason' => 'The tenant connection account has no central record for this store currency.',
            ]);
        }
        if ((bool) $match->livemode !== (bool) $tenantRow->livemode) {
            return array_merge($plan, [
                'action' => 'manual_review',
                'reason' => 'The central record and tenant connection disagree on environment.',
            ]);
        }

        $others = $centralRows->reject(fn ($row) => (int) $row->id === (int) $match->id)
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $reactivate = !(bool) $match->is_active;

        if (!$others && !$reactivate) {
            return $plan;
        }

        return array_merge($plan, [
            'action' => 'keep_connected_account',
            'reason' => 'Keep the record for the account the tenant connection holds verified credentials for; remove superseded records.',
            'keepCentralId' => (int) $match->id,
            'deleteCentralIds' => $others,
            'reactivateCentralId' => $reactivate ? (int) $match->id : null,
        ]);
    }

    /** The account a tenant connection is genuinely connected to, if any. */
    private function verifiedAccount(object $tenantRow): ?string
    {
        $account = (string) ($tenantRow->stripe_account_id ?? '');
        if (!(bool) $tenantRow->is_connected || $account === '' || empty($tenantRow->credentials)) {
            return null;
        }

        try {
            $credentials = json_decode(decrypt($tenantRow->credentials, false), true);
        } catch (Throwable) {
            return null;
        }

        return is_array($credentials)
            && hash_equals($account, (string) ($credentials['stripe_user_id'] ?? ''))
            && !empty($credentials['access_token'])
            ? $account
            : null;
    }

    private function applyPlan(array $plan): void
    {
        $central = DB::connection('central');
        $central->transaction(function () use ($central, $plan) {
            if ($plan['deleteCentralIds']) {
                $central->table('stripe_currency_accounts')->whereIn('id', $plan['deleteCentralIds'])->delete();
            }
            if ($plan['reactivateCentralId']) {
                $central->table('stripe_currency_accounts')->where('id', $plan['reactivateCentralId'])
                    ->update(['is_active' => true, 'updated_at' => now()]);
            }
        });

        if ($plan['deleteTenantId']) {
            DB::connection('tenant')->table('store_stripe_currency_connections')
                ->where('id', $plan['deleteTenantId'])
                ->where('is_connected', false)
                ->delete();
        }
    }
}
