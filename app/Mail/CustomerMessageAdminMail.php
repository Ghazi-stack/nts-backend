<?php

namespace App\Mail;

use App\Models\Logo;
use App\Models\Store;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A customer sent a message about an order from the storefront: sent to
 * the store admin. Same design as the other store emails (store logo or
 * name in the header, store name and URL in the footer), with a button to
 * the dashboard. Replies go to the customer (Reply-To).
 */
class CustomerMessageAdminMail extends StoreMailable
{
    use Queueable, SerializesModels;

    public ?string $logoUrl = null;
    public string $storePath = '#';
    public string $storeName;
    public string $dashboardUrl = '#';

    public function __construct(
        public ?Store $store,
        public string $customerName,
        public ?string $customerEmail,
        public string $orderNumber,
        public string $messageSubject,
        public string $messageBody,
        ?int $legacyStoreId = null
    ) {
        $this->storeName = trim((string) ($store?->name ?? '')) ?: platform_name();
        $this->storePath = $this->storeUrl($store) ?? '#';

        $dashboardUrl = rtrim(trim((string) config('app.dashboard_url', '')), '/');
        if ($dashboardUrl !== '') {
            $this->dashboardUrl = preg_match('#^https?://#i', $dashboardUrl) ? $dashboardUrl : 'https://' . $dashboardUrl;
        }

        $legacyStoreId ??= (int) ($store?->legacy_store_id ?? 0);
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
            subject: 'New customer message: ' . $this->messageSubject . ' (Order #' . $this->orderNumber . ')'
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.customer-message-admin',
            with: [
                'store'          => $this->store,
                'storeName'      => $this->storeName,
                'logoUrl'        => $this->logoUrl,
                'storePath'      => $this->storePath,
                'dashboardUrl'   => $this->dashboardUrl,
                'customerName'   => $this->customerName,
                'customerEmail'  => $this->customerEmail,
                'orderNumber'    => $this->orderNumber,
                'messageSubject' => $this->messageSubject,
                'messageBody'    => $this->messageBody,
            ]
        );
    }

    public function build()
    {
        $mail = $this->setStoreSender($this->store);

        if ($this->customerEmail && filter_var($this->customerEmail, FILTER_VALIDATE_EMAIL)) {
            $mail->replyTo($this->customerEmail, $this->customerName ?: null);
        }

        return $mail;
    }
}
