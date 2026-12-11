<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;
use App\Models\Store;
use App\Models\Logo;
use App\Mail\StoreMailable;

class StoreAccessMail extends StoreMailable
{
    use Queueable, SerializesModels;

    /** Staff security email: always the platform mailer, never the store's SMTP server. */
    protected bool $usesStoreSmtp = false;

    public $userName;
    public $userEmail;
    public $resetLink;
    public $loginLink;
    public $logoUrl;
    public $storePath;
    public $store;
    public $storeName;

    /**
     * @param Store|int|string|null $store the store access is granted to:
     *        the central Store itself, or its operational ID
     *        (stores.legacy_store_id). Never a central stores.id.
     */
    public function __construct($userName, $userEmail, $resetLink, Store|int|string|null $store)
    {
        $this->userName = $userName;
        $this->userEmail = $userEmail;
        $this->resetLink = $resetLink;

        if ($store instanceof Store) {
            $this->store = $store;
        } else {
            // Operational store ID only: no lookup by central stores.id.
            $legacyStoreId = (int) $store;
            $this->store = $legacyStoreId > 0
                ? Store::on('central')->where('legacy_store_id', $legacyStoreId)->first()
                : null;
        }

        $this->storeName = $this->store?->name ?? platform_name();

        // Do not query tenant logos until the correct tenant database
        // connection has been configured.
        $this->logoUrl = null;

        // Store link in the email; '#' (no link) when the store has no URL.
        $this->storePath = $this->storeUrl($this->store) ?? '#';

        $this->loginLink = rtrim(config('app.dashboard_url'), '/') . '/login';
    }

    public function build()
    {
        return $this->setStoreSender($this->store)
            ->subject('Store Access - ' . $this->storeName)
            ->view('emails.store-access')
            ->with([
                'userName'  => $this->userName,
                'userEmail' => $this->userEmail,
                'resetLink' => $this->resetLink,
                'loginLink' => $this->loginLink,
                'logoUrl'   => $this->logoUrl,
                'storePath' => $this->storePath,
                'store'     => $this->store,
                'storeName' => $this->storeName,
            ]);
    }
}
