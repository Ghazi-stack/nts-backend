<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A manual discount session of dashboard order creation (tenant table): the
 * discount a staff member set for one draft-creation workflow, before the
 * draft exists. Found only by the sha256 of its server-generated token,
 * together with the store's legacy ID and the staff member's central user
 * ID taken from the authenticated request, never from the request body.
 */
class PendingManualDiscount extends Model
{
    /** Minutes a session stays valid after its last use (sliding). */
    public const DEFAULT_TTL_MINUTES = 720;

    /** Seconds after which an unfinished draft submission's claim lapses. */
    public const CLAIM_SECONDS = 120;

    protected $table = 'pending_manual_discounts';
    protected $connection = 'tenant';

    protected $fillable = [
        'token_hash',
        'store_id',
        'staff_user_id',
        'discount_amount',
        'currency_code',
        'exchange_rate',
        'expires_at',
        'claimed_at',
    ];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'store_id'        => 'integer',
        'staff_user_id'   => 'integer',
        'discount_amount' => \App\Casts\MoneyDecimal::class,
        'exchange_rate'   => 'float',
        'expires_at'      => 'datetime',
        'claimed_at'      => 'datetime',
    ];

    /** A new session token (64 hex characters, 256 random bits) and its stored hash. */
    public static function newToken(): array
    {
        $token = bin2hex(random_bytes(32));

        return [$token, static::hashToken($token)];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function ttlMinutes(): int
    {
        return max(1, (int) config('services.dashboard_orders.manual_discount_session_minutes', self::DEFAULT_TTL_MINUTES));
    }

    /**
     * The session named by $token, if it belongs to this store and staff
     * member (expired or not: the caller decides). Another staff member's or
     * store's session is indistinguishable from a missing one.
     */
    public static function findForStaff(string $token, int $storeId, int $staffUserId): ?self
    {
        if ($token === '' || strlen($token) > 128) {
            return null;
        }

        return static::query()
            ->where('token_hash', static::hashToken($token))
            ->where('store_id', $storeId)
            ->where('staff_user_id', $staffUserId)
            ->first();
    }

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->isPast();
    }

    /** Removes this staff member's expired sessions in this store (never anyone else's). */
    public static function pruneExpiredFor(int $storeId, int $staffUserId): void
    {
        static::query()
            ->where('store_id', $storeId)
            ->where('staff_user_id', $staffUserId)
            ->where('expires_at', '<', now())
            ->delete();
    }
}
