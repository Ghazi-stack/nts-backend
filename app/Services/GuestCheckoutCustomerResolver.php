<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Resolves guest checkout customers without linking an account by email alone. */
class GuestCheckoutCustomerResolver
{
    /** @var array<string, true> */
    private array $heldLocks = [];

    public function __construct(private int $lockTimeoutSeconds = 10) {}

    /**
     * Reuse the oldest unlinked customer for this store and normalized email,
     * or create one. Existing customer details are deliberately left intact.
     *
     * Call from the checkout transaction so the lock remains held until the
     * order/customer transaction commits or rolls back. A MySQL advisory lock
     * protects the missing-row case across app workers without imposing a new
     * schema constraint on legacy customer data.
     */
    public function resolveOrCreate(int $storeId, string $email, array $attributes): Customer
    {
        $email = self::normalizeEmail($email);
        if ($email === '') {
            throw new RuntimeException('A valid email is required to resolve a guest checkout customer.');
        }

        $connection = DB::connection('tenant');
        $lockName = self::lockName((string) $connection->getDatabaseName(), $storeId, $email);
        $lock = $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$lockName, $this->lockTimeoutSeconds]);

        if ((int) ($lock->acquired ?? 0) !== 1) {
            throw new RuntimeException('Guest customer resolution is busy. Please retry checkout.');
        }

        $this->heldLocks[$lockName] = true;

        $customer = Customer::query()
            ->where('store_id', $storeId)
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            // A guest cannot claim an account customer by knowing its
            // email. Historical duplicates are preserved; use the oldest
            // matching unlinked row deterministically.
            ->whereNotExists(function ($linked) {
                $linked->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.customer_id', 'customers.id');
            })
            ->orderBy('id')
            // A locking read sees rows committed while this request waited
            // for GET_LOCK, even under MySQL's REPEATABLE READ isolation.
            ->lockForUpdate()
            ->first();

        if ($customer) {
            return $customer;
        }

        $attributes['store_id'] = $storeId;
        $attributes['email'] = $email;
        $attributes['user_type'] = 'guest';

        return Customer::create($attributes);
    }

    /** Release locks after the enclosing checkout transaction has ended. */
    public function releaseLocks(): void
    {
        $connection = DB::connection('tenant');
        foreach (array_keys($this->heldLocks) as $lockName) {
            $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$lockName]);
            unset($this->heldLocks[$lockName]);
        }
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /** Stable, tenant-database/store/email-scoped MySQL lock name (<= 64 chars). */
    private static function lockName(string $database, int $storeId, string $email): string
    {
        return 'nts_guest_customer_' . substr(hash('sha256', $database . "\0" . $storeId . "\0" . $email), 0, 40);
    }
}
