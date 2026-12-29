<?php

namespace App\Services\Checkout;

use App\Models\Customer;
use App\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * A registered customer's store credit used at checkout, like BigCommerce:
 * applied after shipping, handling, discounts and gift certificates, for
 * at most what is left to pay.
 *
 * The balance (customers.store_credit) is kept in the store's default
 * currency. As BigCommerce ("Store credit in default currency"), only a
 * checkout in the default currency can use it. Orders keep what it paid
 * in store_credit_amount (order currency).
 *
 * Nothing changes until the tenant migration
 * 2026_12_28_000001_add_store_credit_to_checkout has run: before that the
 * store credit is never applied.
 */
class StoreCredit
{
    public const TABLE = 'customer_store_credit_transactions';

    /** @var array<string, bool> only "yes" is remembered (see OrderConsignment::installed) */
    private static array $installed = [];

    public static function installed(): bool
    {
        $connection = DB::connection('tenant');
        $key = (string) $connection->getDatabaseName();
        if (self::$installed[$key] ?? false) {
            return true;
        }
        try {
            $schema = $connection->getSchemaBuilder();

            return self::$installed[$key] = $schema->hasColumn('orders', 'store_credit_amount')
                && $schema->hasTable(self::TABLE);
        } catch (\Throwable) {
            return false;
        }
    }

    /** The signed-in shopper's customer record in this store, or null (guest). */
    public function customerFor(mixed $user, int $storeId): ?Customer
    {
        $customerId = (int) ($user->customer_id ?? 0);
        if ($customerId < 1) {
            return null;
        }

        return Customer::query()->where('store_id', $storeId)->find($customerId);
    }

    /**
     * How much store credit pays of $total (order currency).
     *
     * @return array{available: float, amount: float, base: float, balance: float, customerId: ?int}
     *   available: the whole balance in the order currency; amount: what is
     *   applied (0 unless $use); base: the same amount in the default
     *   currency (taken off the balance); balance: the balance itself.
     */
    public function quote(?Customer $customer, bool $use, float $exchangeRate, float $total, int $decimals, bool $lock = false, ?string $currencyCode = null): array
    {
        $defaultCode = $customer ? app(\App\Services\CurrencyPrecision::class)->defaultCurrency($customer->store_id)?->code : null;
        $none = ['available' => 0.0, 'amount' => 0.0, 'base' => 0.0, 'balance' => 0.0, 'customerId' => $customer?->id, 'currencyCode' => $defaultCode];
        if (!$customer || !self::installed()) {
            return $none;
        }
        // As BigCommerce ("Store credit in default currency"): the balance is
        // in the store's default currency and is used only by a checkout in
        // that currency. Another checkout currency shows 0 available.
        if ($currencyCode !== null && $defaultCode !== null && strcasecmp($currencyCode, (string) $defaultCode) !== 0) {
            return ['balance' => round(max(0.0, (float) $customer->store_credit), 2)] + $none;
        }
        if ($lock) {
            $customer = Customer::query()->whereKey($customer->id)->lockForUpdate()->first() ?? $customer;
        }

        $balance = round(max(0.0, (float) $customer->store_credit), 2);
        // Default-currency checkout: no conversion. A caller that sends no
        // currency code keeps the earlier conversion at its exchange rate.
        $rate = $currencyCode !== null ? 1.0 : ($exchangeRate > 0 ? $exchangeRate : 1.0);
        // Never more than the balance is worth in the order currency.
        $factor = 10 ** max(0, $decimals);
        $available = floor(round($balance * $rate * $factor, 6)) / $factor;
        $result = ['available' => $available, 'balance' => $balance] + $none;

        $total = round(max(0.0, $total), $decimals);
        if (!$use || $available <= 0 || $total <= 0) {
            return $result;
        }

        $amount = round(min($available, $total), $decimals);
        // All of it used: the whole balance; part of it: converted back.
        $base = $amount >= $available ? $balance : min($balance, round($amount / $rate, 2));

        return array_merge($result, ['amount' => $amount, 'base' => $base]);
    }

    /** New order-calculate response keys. */
    public static function payload(array $quote, bool $use): array
    {
        return [
            'useStoreCredit'       => $use && $quote['amount'] > 0,
            'storeCreditAvailable' => $quote['available'],
            'storeCreditAmount'    => $quote['amount'],
            // New: the balance and its currency (the store default). With
            // storeCreditAvailable 0 and a balance above 0, the checkout
            // currency is not the default one: credit works only in that.
            'storeCreditBalance'      => $quote['balance'] ?? 0.0,
            'storeCreditCurrencyCode' => $quote['currencyCode'] ?? null,
        ];
    }

    /**
     * Takes the used credit off the customer's balance. Called inside the
     * checkout transaction after quote(..., lock: true), so it rolls back
     * with a failed payment.
     *
     * @param array<int, array{order: Order, amount: float}> $shares what each order of the checkout used (order currency)
     * @return bool false when the balance no longer covers it
     */
    public function redeem(array $quote, array $shares, string $currencyCode): bool
    {
        if ($quote['base'] <= 0 || !$quote['customerId']) {
            return true;
        }
        $base = round($quote['base'], 2);
        $updated = Customer::query()
            ->whereKey($quote['customerId'])
            ->where('store_credit', '>=', $base)
            ->update(['store_credit' => DB::raw('store_credit - ' . number_format($base, 2, '.', ''))]);
        if ($updated !== 1) {
            return false;
        }
        $balanceAfter = (float) Customer::query()->whereKey($quote['customerId'])->value('store_credit');

        // One row per order of the checkout, their default-currency parts adding up to $base.
        $left = $base;
        $total = array_sum(array_map(fn ($share) => (float) $share['amount'], $shares)) ?: 1.0;
        $shares = array_values(array_filter($shares, fn ($share) => (float) $share['amount'] > 0));
        foreach ($shares as $index => $share) {
            $part = $index === count($shares) - 1 ? $left : round($base * (float) $share['amount'] / $total, 2);
            $left = round($left - $part, 2);
            $this->record($share['order'], (int) $quote['customerId'], 'redeemed', -$part, (float) $share['amount'], $balanceAfter, $currencyCode);
        }

        return true;
    }

    /** Ledger row of a refund paid as store credit (the balance is updated by the refund). */
    public function recordRefund(Order $order, float $base, float $orderAmount, ?int $staffUserId = null): void
    {
        if (!self::installed() || !$order->customer_id) {
            return;
        }
        $balance = (float) Customer::query()->whereKey($order->customer_id)->value('store_credit');
        $this->record($order, (int) $order->customer_id, 'refunded', $base, $orderAmount, $balance, (string) $order->currency_code, 'Refund', $staffUserId);
    }

    /** Order column of the used credit; empty when none, so other orders are written as before. */
    public static function orderColumns(float $amount): array
    {
        return $amount > 0 && self::installed() ? ['store_credit_amount' => $amount] : [];
    }

    /** What the order's store credit paid, in the order currency. */
    public static function usedBy(Order $order): float
    {
        return round((float) ($order->getAttributes()['store_credit_amount'] ?? 0), 6);
    }

    /**
     * What the order's store credit took off the customer's balance, in the
     * store's default currency (the balance currency), from the ledger. 0
     * when none or before the migration ran.
     */
    public static function usedBaseBy(Order $order): float
    {
        if (!self::installed() || self::usedBy($order) <= 0) {
            return 0.0;
        }
        try {
            $sum = (float) DB::connection('tenant')->table(self::TABLE)
                ->where('order_id', $order->id)
                ->where('event', 'redeemed')
                ->sum('amount');
        } catch (\Throwable) {
            return 0.0;
        }

        return round(abs($sum), 2);
    }

    private function record(Order $order, int $customerId, string $event, float $amount, float $orderAmount, ?float $balanceAfter, string $currencyCode, ?string $note = null, ?int $userId = null): void
    {
        DB::connection('tenant')->table(self::TABLE)->insert([
            'store_id'      => $order->store_id,
            'customer_id'   => $customerId,
            'order_id'      => $order->id,
            'event'         => $event,
            'amount'        => $amount,
            'balance_after' => $balanceAfter,
            'order_amount'  => $orderAmount,
            'currency_code' => $currencyCode ?: null,
            'note'          => $note,
            'user_id'       => $userId,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }
}
