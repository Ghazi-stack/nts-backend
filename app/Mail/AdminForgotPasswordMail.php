<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use App\Models\Store;
use App\Mail\StoreMailable;

class AdminForgotPasswordMail extends StoreMailable
{
    use Queueable, SerializesModels;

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

        $this->storeName = $this->store?->name ?: config('app.name', 'Store');

        // Do not query tenant logos: no tenant database connection is
        // configured on this route (same as StoreAccessMail).
        $this->logoUrl = null;

        // Store link in the email; '#' (no link) when the store has no URL.
        $this->storePath = $this->storeUrl($this->store) ?? '#';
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
