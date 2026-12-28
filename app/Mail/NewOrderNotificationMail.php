<?php

namespace App\Mail;

use App\Models\Logo;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;

/**
 * Store alert (Settings > Order notifications > Email message): a customer
 * placed an order. Sent to the store's notification address, never to the
 * customer.
 */
class NewOrderNotificationMail extends StoreMailable
{
    use Queueable, SerializesModels;

    public $order;
    public $store;
    public $logoUrl;
    public $storePath;

    public function __construct(Order $order)
    {
        $this->order = $order;

        $this->store = $this->findStoreByLegacyId((int) $order->store_id);
        $this->storePath = $this->storeUrl($this->store);

        $logo = Logo::where('store_id', $order->store_id)->first();
        $this->logoUrl = $logo ? $logo->logo_url : null;
    }

    public function build()
    {
        $this->order->loadMissing('billingInformation');

        $billing = $this->order->billingInformation;
        $billingAddress = is_array($this->order->billing_address) ? $this->order->billing_address : [];

        $customerName = trim(
            ($billing?->first_name ?? $billingAddress['firstName'] ?? '') . ' ' . ($billing?->last_name ?? $billingAddress['lastName'] ?? '')
        );
        if ($customerName === '') {
            $customerName = (string) ($this->order->name ?? '');
        }

        $customerEmail = $billing?->email ?? $billingAddress['email'] ?? $this->order->email ?? null;

        return $this->setStoreSender($this->store)
            ->subject('New order #' . $this->order->order_number . ' - ' . ($this->store?->name ?: platform_name()))
            ->view('emails.new-order-notification')
            ->with([
                'order'         => $this->order,
                'customerName'  => $customerName,
                'customerEmail' => $customerEmail,
                'store'         => $this->store,
                'storePath'     => $this->storePath,
                'logoUrl'       => $this->logoUrl,
            ]);
    }
}
