<?php

namespace App\Mail;

use App\Models\Logo;
use App\Models\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Two-factor login code (Dashboard > two-factor authentication, email type).
 *
 * With a store (the store the login is for): sent as that store, with the
 * same design as the other store emails: the store logo (or name) in the
 * header, and the store name, URL and "Go shopping" in the footer.
 *
 * Without a store: sent and branded as the platform (config
 * app.platform_name, "XLCommerce"), as BigCommerce sends its login codes as
 * "BigCommerce"; the footer links to the dashboard.
 */
class TwoFactorOtpMail extends StoreMailable
{
    use Queueable, SerializesModels;

    /** Staff security email: always the platform mailer, never the store's SMTP server. */
    protected bool $usesStoreSmtp = false;

    public ?string $logoUrl = null;
    public string $storePath = '#';
    public string $brandName;
    public bool $isPlatform;

    public ?Store $store = null;

    /**
     * @param Store|int|null $store the store, or its legacy store ID (older callers)
     */
    public function __construct(
        public string $otp,
        public string $userName,
        Store|int|null $store = null,
        public ?string $userEmail = null
    ) {
        if (is_int($store)) {
            $store = Store::on('central')->where('legacy_store_id', $store)->first();
        }
        $this->store = $store;

        $storeName = trim((string) ($store?->name ?? ''));
        $this->isPlatform = $storeName === '';
        $this->brandName = $this->isPlatform ? self::platformName() : $storeName;

        if ($this->isPlatform) {
            // Platform email: the footer links to the dashboard.
            $dashboardUrl = rtrim(trim((string) config('app.dashboard_url', '')), '/');
            if ($dashboardUrl !== '') {
                $this->storePath = preg_match('#^https?://#i', $dashboardUrl) ? $dashboardUrl : 'https://' . $dashboardUrl;
            }

            return;
        }

        $storeUrl = $this->storeUrl($store);
        if ($storeUrl !== null) {
            $this->storePath = $storeUrl;
        }

        // The logo lives in the tenant database (store_id = legacy store ID).
        // It is read only when that database is connected (not at login);
        // without a logo the store name is shown.
        $legacyStoreId = (int) ($store?->legacy_store_id ?? 0);
        if ($legacyStoreId > 0 && config('database.connections.tenant.database')) {
            try {
                $this->logoUrl = Logo::where('store_id', $legacyStoreId)->value('logo_url');
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    public static function platformName(): string
    {
        return platform_name();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your Login Verification Code - ' . $this->brandName
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.two-factor-otp',
            with: [
                'otp'        => $this->otp,
                'userName'   => $this->userName,
                'userEmail'  => $this->userEmail,
                'store'      => $this->store,
                'logoUrl'    => $this->logoUrl,
                'storePath'  => $this->storePath,
                'brandName'  => $this->brandName,
                'isPlatform' => $this->isPlatform,
            ]
        );
    }

    public function build()
    {
        if ($this->isPlatform) {
            return $this->from(config('mail.from.address'), $this->brandName);
        }

        return $this->setStoreSender($this->store);
    }
}
