<?php

namespace App\Support;

use App\Models\Order;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Who may read a placed order on the storefront, and the shared helpers the
 * storefront order endpoints use (shopper identity, ISO-8601 dates).
 *
 * Every lookup is already scoped to the store (orders.store_id =
 * current_store_id()), not-draft and the exact order number. On top of that:
 *
 *  - Registered customer's order (orders.user_id set): only the signed-in
 *    owner (a valid token of that user). A guest session that placed the
 *    order also opens it when the request is not signed in (orders.session_id
 *    is only stored for orders placed without a token). A billing email
 *    never opens it.
 *  - Guest order (orders.user_id NULL): the X-Session-ID that placed it
 *    (normalized), or the order's billing email, signed in or not. The email
 *    is accepted only for a genuine guest order: one whose customer record is
 *    not linked to a registered account.
 *
 * A token that does not resolve (missing, "null", "undefined", expired,
 * another store's user) is simply no identity: the request is a guest request.
 */
final class StorefrontOrderAccess
{
    /**
     * The signed-in shopper of this store, or null. A token of a user that
     * belongs to another store is no identity here.
     */
    public static function shopper(Request $request, $storeId): ?User
    {
        $user = auth('sanctum')->user();
        if (!$user instanceof User) {
            return null;
        }
        if ($user->store_id !== null && $storeId !== null && (int) $user->store_id !== (int) $storeId) {
            return null;
        }

        return $user;
    }

    public static function isOwner(Order $order, ?User $shopper): bool
    {
        return $shopper !== null
            && $order->user_id !== null
            && (int) $order->user_id === (int) $shopper->id;
    }

    /** The order's guest session matches the request's X-Session-ID (any stored spelling). */
    public static function sessionMatches(Order $order, Request $request): bool
    {
        $stored = $order->session_id;
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        return in_array($stored, GuestSession::lookupValuesFromRequest($request), true);
    }

    /** The billing email of the order equals $email (trimmed, case-insensitive). */
    public static function billingEmailMatches(Order $order, ?string $email): bool
    {
        $email = strtolower(trim((string) $email));
        if ($email === '') {
            return false;
        }
        $order->loadMissing('billingInformation');
        $billingEmail = strtolower(trim((string) optional($order->billingInformation)->email));

        return $billingEmail !== '' && hash_equals($billingEmail, $email);
    }

    /**
     * A genuine guest order: not attached to a user account, and its customer
     * record is not linked to one either.
     */
    public static function isGuestOrder(Order $order): bool
    {
        if ($order->user_id !== null) {
            return false;
        }
        if (!$order->customer_id) {
            return true;
        }

        return !(new User())->setConnection('tenant')->newQuery()
            ->where('customer_id', $order->customer_id)
            ->exists();
    }

    /** The access rules described on the class. */
    public static function canRead(Order $order, Request $request, ?User $shopper, ?string $email): bool
    {
        if (self::isOwner($order, $shopper)) {
            return true;
        }

        if ($order->user_id !== null) {
            // A registered customer's order: never by email. The session that
            // placed it only when the caller is not signed in as someone else.
            return $shopper === null && self::sessionMatches($order, $request);
        }

        if (self::sessionMatches($order, $request)) {
            return true;
        }

        return self::billingEmailMatches($order, $email) && self::isGuestOrder($order);
    }

    /**
     * ISO-8601 timestamp (with offset) of a datetime value, or null.
     * Date-only values (Y-m-d) are returned as Y-m-d.
     */
    public static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return $value;
        }
        try {
            $date = $value instanceof CarbonInterface ? $value : Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }

        return $date->toIso8601String();
    }

    /** ISO-8601 calendar date (Y-m-d) of a date value, or null. */
    public static function isoDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $date = $value instanceof CarbonInterface ? $value : Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }

        return $date->format('Y-m-d');
    }
}
