<?php

namespace App\Mail;

use App\Services\TransactionalEmailContext;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;
use App\Models\Store;
use App\Models\Logo;
use App\Mail\StoreMailable;

class OrderPlacedMail extends StoreMailable
{
    use Queueable, SerializesModels;

    /** store_id used by transactional_email_templates (legacy store id) */
    protected $templateStoreId;

    public $order;
    public $customer;
    public $logoUrl;
    public $storePath;
    public $store;

    public function __construct($order, $customer, $storeId = null)
    {
        $this->order = $order;
        $this->customer = $customer;

        $sid = $storeId ?? ($order->store_id ?? null);
        $this->templateStoreId = $sid;

        if (!$sid) {
            throw new \Exception('Store ID not provided.');
        }

        $this->store = Store::where('legacy_store_id', $sid)->first();

        if (!$this->store) {
            throw new \Exception("Store not found for legacy_store_id: {$sid}");
        }

        $logo = Logo::where('store_id', $sid)->first();
        $this->logoUrl = $logo ? $logo->logo_url : null;

        if (!$this->store || empty($this->store->base_url)) {
            throw new \Exception('Store URL not found.');
        }

        $this->storePath = rtrim($this->store->base_url, '/');
    }

    public function build()
    {
        // Store's dashboard template ("Order Email"), else the default Blade email.
        if ($this->buildFromStoreTemplate($this->store, $this->templateStoreId, 'order_email', function () {
            $order = TransactionalEmailContext::order($this->order);
            $billing = $order['billing_address'] ?? [];

            return TransactionalEmailContext::base($this->store, $this->logoUrl) + [
                'order'    => $order,
                'customer' => TransactionalEmailContext::customer(
                    $billing['first_name'] ?? data_get($this->customer, 'first_name'),
                    $billing['email'] ?? data_get($this->customer, 'email'),
                    $billing['full_name'] ?? null
                ),
                'links'    => ['order_status' => TransactionalEmailContext::orderUrl($this->storePath, $this->order), 'account' => $this->storePath],
            ];
        })) {
            // Payment instructions and the shopper's display currency.
            $this->html(\App\Support\OrderPaymentEmailNotes::addTo((string) $this->html, $this->order));

            return $this;
        }
        $orderNumber = is_array($this->order) ? ($this->order['orderNumber'] ?? $this->order['order_number'] ?? '') : ($this->order->order_number ?? '');

        return $this->setStoreSender($this->store)->subject('Your ' . ($this->store?->name ?? platform_name()) . ' Order Confirmation (' . $orderNumber . ')')
            ->view('emails.order_placed')
            ->with([
                'order'     => $this->order,
                'customer'  => $this->customer,
                'logoUrl'   => $this->logoUrl,
                'storePath' => $this->storePath,
                'store'     => $this->store,
            ]);
    }
}
