<?php

namespace App\Console\Commands;

use App\Mail\AbandonedCartEmail;
use App\Models\Cart;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class SendAbandonedCartEmails extends Command
{
    protected $signature   = 'cart:send-abandoned-emails';
    protected $description = 'Send abandoned cart emails to users (1hr, 24hr, 48hr)';

    public function handle(): int
    {
        // Retired: this command never connected to a store's tenant database
        // (carts are tenant data), so it cannot run. It is not scheduled;
        // cart:send-abandoned-reminders (scheduled every five minutes) loops
        // the active stores, connects each tenant and sends these emails.
        // The name is kept so an external caller fails visibly, not silently.
        $this->error('cart:send-abandoned-emails is retired. Use cart:send-abandoned-reminders.');

        return self::FAILURE;
    }

    /** Previous implementation, not reachable; kept for reference. */
    private function legacyHandle(): void
    {
        $this->info('Checking abandoned cart emails...');

        $this->sendFirstEmail();
        $this->sendSecondEmail();
        $this->sendThirdEmail();

        $this->info('Done!');
    }

    // ─────────────────────────────────────────────────────────────
    // 1 Hour Email
    // ─────────────────────────────────────────────────────────────
    private function sendFirstEmail(): void
    {
        $carts = Cart::with(['user.customer', 'product.images'])
            ->whereNotNull('user_id')
            ->whereNull('email_1hr_sent_at')
            ->where('updated_at', '<=', now()->subHour())
            ->where('updated_at', '>=', now()->subHours(23))
            ->whereHas('user.customer', fn($q) => $q->where('receive_review_emails', 1))
            ->get()
            ->groupBy('user_id');

        foreach ($carts as $userId => $userCarts) {
            $user    = $userCarts->first()->user;
            $storeId = $userCarts->first()->store_id;

            if (!$user || !$user->email) continue;

            $cartItems    = $this->formatCartItems($userCarts);
            $checkoutLink = $this->getCheckoutLink($storeId);

            try {
                Mail::to($user->email)->send(new AbandonedCartEmail(
                    user: $user,
                    cartItems: $cartItems,
                    emailType: '1hr',
                    checkoutLink: $checkoutLink,
                    storeId: $storeId
                ));

                Cart::where('user_id', $userId)
                    ->whereNull('email_1hr_sent_at')
                    ->update(['email_1hr_sent_at' => now()]);

                $this->info("1hr email sent - {$user->email}");
            } catch (\Exception $e) {
                $this->error("1hr email failed - {$user->email}: " . $e->getMessage());
            }
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 24 Hour Email
    // ─────────────────────────────────────────────────────────────
    private function sendSecondEmail(): void
    {
        $carts = Cart::with(['user.customer', 'product.images'])
            ->whereNotNull('user_id')
            ->whereNotNull('email_1hr_sent_at')
            ->whereNull('email_24hr_sent_at')
            ->where('updated_at', '<=', now()->subHours(24))
            ->where('updated_at', '>=', now()->subHours(47))
            ->whereHas('user.customer', fn($q) => $q->where('receive_review_emails', 1))
            ->get()
            ->groupBy('user_id');

        foreach ($carts as $userId => $userCarts) {
            $user    = $userCarts->first()->user;
            $storeId = $userCarts->first()->store_id;

            if (!$user || !$user->email) continue;

            $cartItems    = $this->formatCartItems($userCarts);
            $checkoutLink = $this->getCheckoutLink($storeId);

            try {
                Mail::to($user->email)->send(new AbandonedCartEmail(
                    user: $user,
                    cartItems: $cartItems,
                    emailType: '24hr',
                    checkoutLink: $checkoutLink,
                    storeId: $storeId
                ));

                Cart::where('user_id', $userId)
                    ->whereNull('email_24hr_sent_at')
                    ->update(['email_24hr_sent_at' => now()]);

                $this->info("24hr email sent - {$user->email}");
            } catch (\Exception $e) {
                $this->error("24hr email failed - {$user->email}: " . $e->getMessage());
            }
        }
    }

    // ─────────────────────────────────────────────────────────────
    // 48 Hour Email (Last)
    // ─────────────────────────────────────────────────────────────
    private function sendThirdEmail(): void
    {
        $carts = Cart::with(['user.customer', 'product.images'])
            ->whereNotNull('user_id')
            ->whereNotNull('email_24hr_sent_at')
            ->whereNull('email_48hr_sent_at')
            ->where('updated_at', '<=', now()->subHours(48))
            ->whereHas('user.customer', fn($q) => $q->where('receive_review_emails', 1))
            ->get()
            ->groupBy('user_id');

        foreach ($carts as $userId => $userCarts) {
            $user    = $userCarts->first()->user;
            $storeId = $userCarts->first()->store_id;

            if (!$user || !$user->email) continue;

            $cartItems    = $this->formatCartItems($userCarts);
            $checkoutLink = $this->getCheckoutLink($storeId);

            try {
                Mail::to($user->email)->send(new AbandonedCartEmail(
                    user: $user,
                    cartItems: $cartItems,
                    emailType: '48hr',
                    checkoutLink: $checkoutLink,
                    storeId: $storeId
                ));

                Cart::where('user_id', $userId)
                    ->whereNull('email_48hr_sent_at')
                    ->update(['email_48hr_sent_at' => now()]);

                $this->info("48hr email sent - {$user->email}");
            } catch (\Exception $e) {
                $this->error("48hr email failed - {$user->email}: " . $e->getMessage());
            }
        }
    }

    // ─────────────────────────────────────────────────────────────
    // Checkout link - store ke base_url se
    // ─────────────────────────────────────────────────────────────
    private function getCheckoutLink(int $storeId): string
    {
        // carts.store_id is the operational store ID (stores.legacy_store_id),
        // the same store AbandonedCartEmail resolves for the email itself.
        $store = app(\App\Services\StoreIdentity::class)->storeForStoreId($storeId);
        $baseUrl = $store?->base_url ?: config('app.frontend_url');
        return rtrim($baseUrl, '/') . '/checkout';
    }

    // ─────────────────────────────────────────────────────────────
    // Format cart items for email
    // ─────────────────────────────────────────────────────────────
    private function formatCartItems($carts): array
    {
        return $carts->map(function ($cart) {
            $product   = $cart->product;
            $thumbnail = $product?->images?->where('is_primary', 1)->first()?->path
                ?? $product?->images?->first()?->path;

            return [
                'name'      => $product?->name ?? 'Product',
                'sku'       => $product?->sku ?? '',
                'quantity'  => $cart->quantity,
                'thumbnail' => $thumbnail ? url($thumbnail) : null,
            ];
        })->toArray();
    }
}
