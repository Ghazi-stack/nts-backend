<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use App\Models\Logo;
use App\Models\Store;
use App\Mail\StoreMailable;

class AdminForgotPasswordMail extends StoreMailable
{
    use Queueable, SerializesModels;

    /** Staff security email: always the platform mailer, never the store's SMTP server. */
    protected bool $usesStoreSmtp = false;

    public $userName;
    public $userEmail;
    public $resetLink;
    public $logoUrl;
    public $storePath;
    public $store;
    public $storeName;

    /**
     * @param Store|int|string|null $store the store the reset was requested
     *        through: the central Store itself, or its operational ID
     *        (stores.legacy_store_id). Null sends an unbranded email.
     *
     * Every branding value is resolved here and kept on the mailable
     * (the Store is serialized by its own key), so a queued copy renders
     * for this store whatever store a later request is for.
     */
    public function __construct($userName, $userEmail, $resetLink, Store|int|string|null $store)
    {
        $this->userName = $userName;
        $this->userEmail = $userEmail;
        $this->resetLink = $resetLink;

        if ($store instanceof Store) {
            $this->store = $store;
        } else {
            // Operational store ID only: never a lookup by central stores.id.
            $legacyStoreId = (int) $store;
            $this->store = $legacyStoreId > 0
                ? Store::on('central')->where('legacy_store_id', $legacyStoreId)->first()
                : null;
        }

        // Same fallback as the other store emails (never the framework's
        // APP_NAME, which showed "Laravel" in unbranded emails).
        $this->storeName = $this->store?->name ?: platform_name();

        $this->logoUrl = $this->resolveLogoUrl($this->store);

        // Store link in the email; '#' (no link) when the store has no URL.
        $this->storePath = $this->storeUrl($this->store) ?? '#';
    }

    /**
     * The store's logo (tenant logos table, store_id = legacy store ID),
     * same as StoreOwnershipTransferOtpMail: read only when a tenant
     * database is already connected. Otherwise the store name is shown.
     */
    private function resolveLogoUrl(?Store $store): ?string
    {
        $legacyStoreId = (int) ($store?->legacy_store_id ?? 0);

        if ($legacyStoreId > 0 && config('database.connections.tenant.database')) {
            try {
                return Logo::where('store_id', $legacyStoreId)->value('logo_url');
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return null;
    }

    public function build()
    {
        return $this->setStoreSender($this->store)->subject('Reset Your Password - ' . $this->storeName)
            ->view('emails.admin-forgot-password')
            ->with([
                'userName'  => $this->userName,
                'userEmail' => $this->userEmail,
                'resetLink' => $this->resetLink,
                'logoUrl'   => $this->logoUrl,
                'storePath' => $this->storePath,
                'store'     => $this->store,
                'storeName' => $this->storeName,
            ]);
    }
}
