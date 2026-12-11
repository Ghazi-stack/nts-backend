<?php

namespace App\Mail;

use App\Models\Logo;
use App\Models\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Verification code sent to the current store owner before the store's
 * ownership is transferred to another user (BigCommerce flow).
 *
 * Same design as the other store emails: the store logo (or name) in the
 * header, and the store name, URL and "Go shopping" in the footer.
 */
class StoreOwnershipTransferOtpMail extends StoreMailable
{
    use Queueable, SerializesModels;

    /** Staff security email: always the platform mailer, never the store's SMTP server. */
    protected bool $usesStoreSmtp = false;

    public ?string $logoUrl = null;
    public string $storePath = '#';

    public function __construct(
        public string $otp,
        public string $ownerEmail,
        public string $newOwnerEmail,
        public ?Store $store = null
    ) {
        if (!empty($store?->base_url)) {
            $this->storePath = rtrim($store->base_url, '/');
        }

        // The logo lives in the tenant database (store_id = legacy store ID).
        // This email is sent inside a dashboard request, where the store's
        // tenant database is connected. Without a logo the store name is shown.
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
        return new Envelope(
            subject: 'You have received a new verification code'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.store-ownership-transfer-otp',
            with: [
                'otp'           => $this->otp,
                'ownerEmail'    => $this->ownerEmail,
                'newOwnerEmail' => $this->newOwnerEmail,
                'store'         => $this->store,
                'logoUrl'       => $this->logoUrl,
                'storePath'     => $this->storePath,
            ]
        );
    }

    public function build()
    {
        return $this->setStoreSender($this->store);
    }
}
