<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\User;
use App\Models\CentralUser;
use App\Models\Store;
use App\Models\Logo;
use App\Mail\StoreMailable;

class PasswordResetSuccessMail extends StoreMailable
{
    use Queueable, SerializesModels;

    public $user;
    public $logoUrl;
    public $storePath;
    public $store;

    /**
     * @param User|CentralUser $user a storefront customer (tenant users,
     *        store_id = legacy store ID) or a dashboard user (central users,
     *        e.g. the admin password reset, which runs without a tenant).
     */
    public function __construct(User|CentralUser $user)
    {
        $this->user = $user;

        if ($user instanceof CentralUser) {
            // Dashboard user: the store they own, else one they belong to.
            // No tenant database on this route, so no tenant logo lookup.
            $this->store = Store::on('central')->where('user_id', $user->id)->orderBy('id')->first()
                ?? $user->stores()->orderBy('stores.id')->first();
            $this->logoUrl = null;
        } else {
            $storeId = (int) ($user->store_id ?? 0);
            $this->store = $storeId > 0
                ? Store::on('central')->where('legacy_store_id', $storeId)->first()
                : null;

            $this->logoUrl = null;
            if ($storeId > 0 && config('database.connections.tenant.database')) {
                try {
                    $this->logoUrl = Logo::where('store_id', $storeId)->first()?->logo_url;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        $this->storePath = $this->storePathFor($this->store);
    }

    /**
     * Confirmation for an admin (dashboard) password reset, branded for the
     * store the reset went through. Null sends it unbranded: the store is
     * never guessed from the user's memberships. The Store is kept on the
     * mailable, so a queued copy keeps this store's context.
     */
    public static function forDashboardStore(CentralUser $user, ?Store $store): self
    {
        $mail = new self($user);
        $mail->store = $store;
        $mail->logoUrl = null;
        $mail->storePath = $mail->storePathFor($store);

        return $mail;
    }

    private function storePathFor(?Store $store): string
    {
        // The confirmation is still sent without a storefront URL.
        return !empty($store?->base_url) ? rtrim($store->base_url, '/') : '#';
    }

    public function build()
    {
        // The "Password Reset" template is the reset-link email
        // (CustomResetPasswordNotification), so this confirmation keeps its Blade design.
        return $this->setStoreSender($this->store)->subject('Your Password Was Successfully Reset')
            ->view('emails.reset_password_successful')
            ->with([
                'name'      => $this->user->name,
                'email'     => $this->user->email,
                'logoUrl'   => $this->logoUrl,
                'storePath' => $this->storePath,
                'store'     => $this->store,
            ]);
    }
}
