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
 * Sent as the user's store (sender name = store name, e.g. "NTS"), with the
 * same design as the other store emails: the store logo (or name) in the
 * header, and the store name, URL and "Go shopping" in the footer. Without
 * a store the default sender (MAIL_FROM_NAME) is used.
 */
class TwoFactorOtpMail extends StoreMailable
{
    use Queueable, SerializesModels;

    public ?string $logoUrl = null;
    public string $storePath = '#';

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

    public function envelope(): Envelope
    {
        $storeName = $this->store?->name;

        return new Envelope(
            subject: $storeName
                ? 'Your Login Verification Code - ' . $storeName
                : 'Your Login Verification Code'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.two-factor-otp',
            with: [
                'otp'       => $this->otp,
                'userName'  => $this->userName,
                'userEmail' => $this->userEmail,
                'store'     => $this->store,
                'logoUrl'   => $this->logoUrl,
                'storePath' => $this->storePath,
            ]
        );
    }

    public function build()
    {
        return $this->setStoreSender($this->store);
    }
}
