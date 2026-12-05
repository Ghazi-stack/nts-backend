<?php

namespace App\Support;

/**
 * The guest checkout session sent by the storefront in X-Session-ID.
 *
 * Storefronts often send the value wrapped in quotes or with surrounding
 * whitespace. Every API normalizes it the same way (trim, strip surrounding
 * quotes) before storing it, so one guest has one session value everywhere.
 *
 * Rows saved before normalization was introduced hold the value exactly as it
 * was received (often `"abc"`). Lookups therefore match every spelling of the
 * same session (lookupValues), never another session's rows.
 */
final class GuestSession
{
    private const TRIM_CHARACTERS = " \t\n\r\0\x0B\"'";

    /** The normalized session value, or null when nothing usable was sent. */
    public static function normalize(?string $sessionId): ?string
    {
        $sessionId = trim((string) $sessionId, self::TRIM_CHARACTERS);

        return $sessionId === '' ? null : $sessionId;
    }

    /** The normalized X-Session-ID header of a request. */
    public static function fromRequest(\Illuminate\Http\Request $request): ?string
    {
        return self::normalize($request->header('X-Session-ID'));
    }

    /**
     * Every stored spelling of one guest session: the normalized value, the
     * value wrapped in double or single quotes, and any received value that
     * normalizes to the same session.
     *
     * @param array<int, mixed> $receivedValues
     * @return string[]
     */
    public static function spellings(?string $sessionId, array $receivedValues = []): array
    {
        $normalized = self::normalize($sessionId);
        if ($normalized === null) {
            return [];
        }

        $values = [$normalized, '"' . $normalized . '"', "'" . $normalized . "'"];
        foreach ($receivedValues as $value) {
            if (is_string($value) && self::normalize($value) === $normalized) {
                $values[] = $value;
            }
        }

        return array_values(array_unique($values));
    }

    /** Lookup values for the X-Session-ID header of a request (normalized spellings plus the raw header). */
    public static function lookupValuesFromRequest(\Illuminate\Http\Request $request): array
    {
        $received = $request->header('X-Session-ID');

        return self::spellings($received, [$received]);
    }
}
