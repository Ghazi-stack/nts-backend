<?php

namespace App\Services;

use App\Models\StorePaymentMethod;
use Illuminate\Support\Facades\Log;

/**
 * Human-readable names of offline payment methods (bank_deposit,
 * cash_on_delivery, check, money_order, pay_in_store, ...): the store's own
 * display name (store_payment_methods.display_name, editable by the
 * merchant), else the payment catalog's displayName. Codes are never mapped
 * by a hardcoded list.
 *
 * Read once per store per request (bound as a scoped instance).
 */
class PaymentMethodLabels
{
    /** @var array<int, array<string, string>> store ID => [method code => name] */
    private array $storeNames = [];

    public function __construct(private PaymentSettingsService $settings)
    {
    }

    /** Whether the code is an offline method of the payment catalog. */
    public function isOfflineCode(?string $code): bool
    {
        $code = trim((string) $code);

        return $code !== '' && ($this->settings->getCatalogMethod($code)['category'] ?? null) === 'offline';
    }

    /** The display name of an offline method code; null for any other value. */
    public function offlineName(int $storeId, ?string $code): ?string
    {
        $code = trim((string) $code);
        if (!$this->isOfflineCode($code)) {
            return null;
        }

        $storeName = $this->namesFor($storeId)[$code] ?? null;
        if (is_string($storeName) && trim($storeName) !== '') {
            return trim($storeName);
        }
        $catalogName = $this->settings->getCatalogMethod($code)['displayName'] ?? null;

        return is_string($catalogName) && trim($catalogName) !== '' ? trim($catalogName) : null;
    }

    /**
     * A stored payment method value for display: an offline method code
     * becomes its name; anything else (Stripe label, "Manual payment", a name
     * already saved) is returned unchanged.
     */
    public function forDisplay(?int $storeId, mixed $value): mixed
    {
        if (!is_string($value) || $storeId === null || $storeId < 1) {
            return $value;
        }

        return $this->offlineName($storeId, $value) ?? $value;
    }

    /**
     * Every stored value that means this payment method (its code and its
     * store and catalog names), for filters: orders saved before and after
     * names were stored both match.
     *
     * @return array<int, string>
     */
    public function storedValues(int $storeId, string $value): array
    {
        $value = trim($value);
        $values = [$value];
        $code = $this->isOfflineCode($value) ? $value : $this->codeForName($storeId, $value);
        if ($code !== null) {
            $values[] = $code;
            $values[] = $this->namesFor($storeId)[$code] ?? null;
            $values[] = $this->settings->getCatalogMethod($code)['displayName'] ?? null;
        }

        return array_values(array_unique(array_filter($values, fn ($item) => is_string($item) && trim($item) !== '')));
    }

    /** The offline method code whose store or catalog name is this value (case-insensitive). */
    private function codeForName(int $storeId, string $name): ?string
    {
        $name = strtolower(trim($name));
        foreach ($this->settings->getCatalog() as $code => $method) {
            if (($method['category'] ?? null) !== 'offline') {
                continue;
            }
            foreach ([$this->namesFor($storeId)[$code] ?? null, $method['displayName'] ?? null] as $label) {
                if (is_string($label) && strtolower(trim($label)) === $name) {
                    return (string) $code;
                }
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private function namesFor(int $storeId): array
    {
        if (!array_key_exists($storeId, $this->storeNames)) {
            try {
                $this->storeNames[$storeId] = StorePaymentMethod::forStore($storeId)
                    ->where('category', 'offline')
                    ->pluck('display_name', 'method_code')
                    ->filter(fn ($name) => is_string($name))
                    ->all();
            } catch (\Throwable $e) {
                // A name lookup never breaks an order response.
                Log::warning('Payment method names unavailable.', ['store_id' => $storeId, 'error' => $e->getMessage()]);
                $this->storeNames[$storeId] = [];
            }
        }

        return $this->storeNames[$storeId];
    }
}
