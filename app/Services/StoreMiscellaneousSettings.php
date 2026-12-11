<?php

namespace App\Services;

use App\Models\StoreSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Settings > Store settings > Miscellaneous (BigCommerce-style), read from
 * store_settings.miscellaneous (tenant database, store_id = legacy store id).
 *
 * Every reader fails safe: when the row, the key or the tenant connection is
 * missing, the store keeps the behavior it had before these settings existed
 * (default mailer, MAIL_FROM_SB_ADMIN admin copy, purchasing allowed, no
 * review emails, no review rate limit).
 *
 * Bound as scoped in AppServiceProvider, so settings are cached per request
 * or queued job and a long-running worker never keeps stale ones.
 */
class StoreMiscellaneousSettings
{
    public const SMTP_DEFAULT = 'default';
    public const SMTP_CUSTOM = 'custom';

    /** Stored instead of the plain password; never returned by the API. */
    public const SMTP_PASSWORD_KEY = 'smtpPasswordEncrypted';

    /** Write-only request key for the SMTP password. */
    public const SMTP_PASSWORD_INPUT = 'smtpPassword';

    /** @var array<string, array> */
    private array $cache = [];

    /**
     * The store's raw miscellaneous settings, or [] when there are none.
     */
    public function all($storeId): array
    {
        $key = (string) $storeId;
        if ($key === '' || !is_numeric($key) || (int) $key < 1) {
            return [];
        }

        if (array_key_exists($key, $this->cache)) {
            return $this->cache[$key];
        }

        try {
            $value = StoreSetting::where('store_id', (int) $key)
                ->orderBy('id', 'desc')
                ->value('miscellaneous');

            if (is_string($value)) {
                $value = json_decode($value, true);
            }
        } catch (\Throwable $e) {
            Log::warning('Store miscellaneous settings could not be read; using defaults', [
                'store_id' => $key,
                'error'    => $e->getMessage(),
            ]);
            $value = null;
        }

        return $this->cache[$key] = is_array($value) ? $value : [];
    }

    public function forget($storeId): void
    {
        unset($this->cache[(string) $storeId]);
    }

    // ------------------------------------------------------------------
    // Administrator's Email
    // ------------------------------------------------------------------

    /** The store's "Administrator's Email", or null when unset/invalid. */
    public function administratorEmail($storeId): ?string
    {
        return self::validEmail($this->all($storeId)['administratorEmail'] ?? null);
    }

    /**
     * Where the store's admin copies go: the Administrator's Email when the
     * store set one, else the platform address (MAIL_FROM_SB_ADMIN), as
     * before. Null when neither exists.
     */
    public function adminNotificationEmail($storeId): ?string
    {
        return $this->administratorEmail($storeId)
            ?? self::validEmail(config('mail.admin_notification_address'));
    }

    // ------------------------------------------------------------------
    // Forward order invoices
    // ------------------------------------------------------------------

    /**
     * Addresses that get a copy of every order invoice (order confirmation)
     * email, when "Forward order invoices" is on. Empty when it is off.
     *
     * @return array<int, string>
     */
    public function invoiceForwardRecipients($storeId): array
    {
        $settings = $this->all($storeId);

        if (!self::bool($settings['forwardOrderInvoices'] ?? false)) {
            return [];
        }

        return self::emailList($settings['invoiceEmailRecipient'] ?? null);
    }

    /**
     * Every staff address that gets a copy of an order confirmation: the
     * admin copy plus the forwarded invoice copies, without duplicates.
     *
     * @return array<int, string>
     */
    public function orderConfirmationCopyRecipients($storeId, ?string $customerEmail = null): array
    {
        $recipients = [];
        $customer = strtolower(trim((string) $customerEmail));

        $admin = $this->adminNotificationEmail($storeId);
        if ($admin) {
            $recipients[strtolower($admin)] = $admin;
        }

        foreach ($this->invoiceForwardRecipients($storeId) as $address) {
            $lower = strtolower($address);
            // The customer already gets the email; never send it twice.
            if ($lower !== $customer) {
                $recipients[$lower] ??= $address;
            }
        }

        return array_values($recipients);
    }

    // ------------------------------------------------------------------
    // Allow purchasing
    // ------------------------------------------------------------------

    public function allowsPurchasing($storeId): bool
    {
        $settings = $this->all($storeId);

        return !array_key_exists('allowPurchasing', $settings)
            || self::bool($settings['allowPurchasing']);
    }

    // ------------------------------------------------------------------
    // Product review emails
    // ------------------------------------------------------------------

    /**
     * Days after an order is Shipped/Completed before the review request is
     * sent. Null when review emails are off (empty or 0).
     */
    public function reviewEmailDays($storeId): ?int
    {
        $days = $this->all($storeId)['reviewEmailDays'] ?? null;

        if ($days === null || $days === '' || !is_numeric($days)) {
            return null;
        }

        $days = (int) $days;

        return $days > 0 ? $days : null;
    }

    public function sendsReviewEmailsToGuests($storeId): bool
    {
        return self::bool($this->all($storeId)['sendReviewEmailToGuests'] ?? false);
    }

    // ------------------------------------------------------------------
    // Product review rate limiting
    // ------------------------------------------------------------------

    /**
     * The review rate limit, or null when it is off.
     *
     * @return array{maxReviews: int, minutes: int}|null
     */
    public function reviewRateLimit($storeId): ?array
    {
        $settings = $this->all($storeId);

        if (!self::bool($settings['enableThrottler'] ?? false)) {
            return null;
        }

        $max = (int) ($settings['throttleReviewsPerPeriod'] ?? 1);
        $period = (int) ($settings['throttlePeriodValue'] ?? 30);
        $unit = strtolower((string) ($settings['throttlePeriodUnit'] ?? 'minutes'));

        $minutes = match ($unit) {
            'hour', 'hours'  => $period * 60,
            'day', 'days'    => $period * 1440,
            default          => $period,
        };

        return [
            'maxReviews' => max(1, $max),
            'minutes'    => max(1, $minutes),
        ];
    }

    // ------------------------------------------------------------------
    // SMTP server
    // ------------------------------------------------------------------

    public function usesCustomSmtp($storeId): bool
    {
        return $this->smtpMailerConfig($storeId) !== null;
    }

    /**
     * Laravel "smtp" mailer config for the store's own SMTP server, or null
     * when the store uses the default mail settings (.env).
     */
    public function smtpMailerConfig($storeId): ?array
    {
        $settings = $this->all($storeId);

        if (!self::isCustomSmtpOption($settings['smtpServerOption'] ?? null)) {
            return null;
        }

        $host = trim((string) ($settings['smtpHostname'] ?? ''));
        if ($host === '') {
            return null;
        }

        return self::buildSmtpConfig(
            $host,
            $settings['smtpPort'] ?? null,
            $settings['smtpUsername'] ?? null,
            self::decryptPassword($settings[self::SMTP_PASSWORD_KEY] ?? null)
        );
    }

    /**
     * The From address to use with the store's SMTP server when an email
     * would otherwise go out from the platform address: most SMTP servers
     * reject a sender they do not own. The SMTP username when it is an
     * email address, else the Administrator's Email.
     */
    public function smtpFromAddress($storeId): ?string
    {
        return self::validEmail($this->all($storeId)['smtpUsername'] ?? null)
            ?? $this->administratorEmail($storeId);
    }

    public static function isCustomSmtpOption($option): bool
    {
        return in_array(strtolower(trim((string) $option)), ['custom', 'own', 'smtp'], true);
    }

    public static function buildSmtpConfig(string $host, $port, $username, ?string $password): array
    {
        $port = is_numeric($port) && (int) $port > 0 ? (int) $port : 587;
        $username = trim((string) $username);

        return [
            'transport' => 'smtp',
            // 465 is implicit TLS; other ports upgrade with STARTTLS when offered.
            'scheme'    => $port === 465 ? 'smtps' : 'smtp',
            'host'      => trim($host),
            'port'      => $port,
            'username'  => $username !== '' ? $username : null,
            'password'  => $username !== '' && $password !== null && $password !== '' ? $password : null,
            'timeout'   => 15,
        ];
    }

    public static function encryptPassword(string $password): string
    {
        return Crypt::encryptString($password);
    }

    public static function decryptPassword($encrypted): ?string
    {
        if (!is_string($encrypted) || $encrypted === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (\Throwable $e) {
            Log::warning('Store SMTP password could not be decrypted');

            return null;
        }
    }

    // ------------------------------------------------------------------
    // Saving and API output
    // ------------------------------------------------------------------

    /**
     * Prepares incoming miscellaneous settings for storage: the write-only
     * SMTP password is encrypted, or the stored one is kept when none was
     * sent. A client can never set the encrypted value directly.
     */
    public static function prepareForSave(array $incoming, array $current): array
    {
        $password = $incoming[self::SMTP_PASSWORD_INPUT] ?? null;
        unset($incoming[self::SMTP_PASSWORD_INPUT], $incoming[self::SMTP_PASSWORD_KEY], $incoming['smtpPasswordSet']);

        if (is_string($password) && $password !== '') {
            $incoming[self::SMTP_PASSWORD_KEY] = self::encryptPassword($password);
        } elseif (!empty($current[self::SMTP_PASSWORD_KEY])) {
            $incoming[self::SMTP_PASSWORD_KEY] = $current[self::SMTP_PASSWORD_KEY];
        }

        return $incoming;
    }

    /**
     * Miscellaneous settings as returned by the dashboard API: the SMTP
     * password is never returned, only whether one is saved.
     */
    public static function forDashboard($miscellaneous): ?array
    {
        if (!is_array($miscellaneous)) {
            return $miscellaneous;
        }

        $miscellaneous['smtpPasswordSet'] = !empty($miscellaneous[self::SMTP_PASSWORD_KEY]);
        unset($miscellaneous[self::SMTP_PASSWORD_KEY], $miscellaneous[self::SMTP_PASSWORD_INPUT]);

        return $miscellaneous;
    }

    /**
     * Miscellaneous settings as returned to the public storefront: no SMTP
     * server details at all.
     */
    public static function forStorefront($miscellaneous): ?array
    {
        if (!is_array($miscellaneous)) {
            return $miscellaneous;
        }

        unset(
            $miscellaneous[self::SMTP_PASSWORD_KEY],
            $miscellaneous[self::SMTP_PASSWORD_INPUT],
            $miscellaneous['smtpHostname'],
            $miscellaneous['smtpUsername'],
            $miscellaneous['smtpPort']
        );

        return $miscellaneous;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Comma/semicolon/newline separated addresses, valid ones only.
     *
     * @return array<int, string>
     */
    public static function emailList($value): array
    {
        if (is_array($value)) {
            $value = implode(',', $value);
        }

        $parts = explode(',', str_replace([';', "\n", "\r", "\t"], ',', (string) $value));
        $emails = [];

        foreach ($parts as $part) {
            $email = self::validEmail($part);
            if ($email) {
                $emails[strtolower($email)] ??= $email;
            }
        }

        return array_values($emails);
    }

    /**
     * Invalid entries of an address list (for validation messages).
     *
     * @return array<int, string>
     */
    public static function invalidEmails($value): array
    {
        if (is_array($value)) {
            $value = implode(',', $value);
        }

        $parts = array_map('trim', explode(',', str_replace([';', "\n", "\r", "\t"], ',', (string) $value)));

        return array_values(array_filter(
            $parts,
            fn ($part) => $part !== '' && filter_var($part, FILTER_VALIDATE_EMAIL) === false
        ));
    }

    public static function validEmail($value): ?string
    {
        $email = trim((string) $value);

        return $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    public static function bool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
