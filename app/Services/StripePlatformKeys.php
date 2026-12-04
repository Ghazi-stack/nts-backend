<?php

namespace App\Services;

/**
 * The platform's Stripe API key pairs (config/services.php), validated
 * before any of them is used or published.
 *
 * Charge model: checkout creates direct charges on the store's connected
 * account (PaymentIntent with the Stripe-Account header, authenticated with
 * the PLATFORM secret key). For that model Stripe.js must be initialised with
 * the PLATFORM publishable key and the connected account ID
 * (Stripe(pk, { stripeAccount })). The connected account's own publishable
 * key is neither needed nor used. The platform key is therefore correct
 * platform-level configuration, as long as it belongs to the same
 * environment as the secret key it is paired with and as the connected
 * account (test vs live).
 *
 * A key of the wrong mode (e.g. STRIPE_SANDBOX_KEY unset so the sandbox key
 * falls back to a live STRIPE_KEY) is never returned: the caller reports the
 * environment as unavailable instead of mixing test and live.
 */
class StripePlatformKeys
{
    public const MISSING = 'platform_publishable_key_missing';
    public const MISMATCH = 'platform_keys_environment_mismatch';

    /**
     * Publishable key of the Connect platform for an environment
     * ('sandbox' | 'live'), or null with the reason.
     *
     * @return array{key: ?string, reason: ?string}
     */
    public static function connect(string $environment): array
    {
        if (!in_array($environment, ['sandbox', 'live'], true)) {
            return ['key' => null, 'reason' => self::MISMATCH];
        }

        return self::validated(
            config("services.stripe.connect.{$environment}.key"),
            config("services.stripe.connect.{$environment}.secret"),
            $environment === 'live'
        );
    }

    /**
     * Legacy platform mode (STRIPE_CONNECT_ENABLED off): STRIPE_KEY and
     * STRIPE_SECRET. The environment is the key's own mode; the secret must
     * be of the same mode.
     *
     * @return array{key: ?string, reason: ?string, environment: ?string}
     */
    public static function legacy(): array
    {
        $key = config('services.stripe.key');
        if (!is_string($key) || $key === '') {
            return ['key' => null, 'reason' => self::MISSING, 'environment' => null];
        }

        $live = self::mode($key, 'pk');
        if ($live === null) {
            return ['key' => null, 'reason' => self::MISMATCH, 'environment' => null];
        }

        $result = self::validated($key, config('services.stripe.secret'), $live);

        return $result + ['environment' => $result['key'] !== null ? ($live ? 'live' : 'sandbox') : null];
    }

    /**
     * Whether a secret (or restricted) key belongs to the given mode.
     * Unknown formats are rejected.
     */
    public static function secretMatches(mixed $secret, bool $live): bool
    {
        return is_string($secret) && self::mode($secret, 'secret') === $live;
    }

    /** @return array{key: ?string, reason: ?string} */
    private static function validated(mixed $key, mixed $secret, bool $live): array
    {
        if (!is_string($key) || $key === '') {
            return ['key' => null, 'reason' => self::MISSING];
        }

        if (self::mode($key, 'pk') !== $live) {
            return ['key' => null, 'reason' => self::MISMATCH];
        }

        // The secret is checked only when present: a missing secret is
        // reported by the payment flow ("API secret is not configured").
        if (is_string($secret) && $secret !== '' && self::mode($secret, 'secret') !== $live) {
            return ['key' => null, 'reason' => self::MISMATCH];
        }

        return ['key' => $key, 'reason' => null];
    }

    /** true = live, false = test, null = not a key of that kind. */
    private static function mode(string $key, string $kind): ?bool
    {
        $prefixes = $kind === 'pk' ? ['pk'] : ['sk', 'rk'];
        foreach ($prefixes as $prefix) {
            if (str_starts_with($key, $prefix . '_live_')) {
                return true;
            }
            if (str_starts_with($key, $prefix . '_test_')) {
                return false;
            }
        }

        return null;
    }
}
