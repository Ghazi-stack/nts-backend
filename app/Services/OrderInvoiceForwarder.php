<?php

namespace App\Services;

use App\Mail\PaymentInvoiceMail;
use App\Models\Logo;
use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Settings > Miscellaneous > Forward Order Invoices: when a customer places
 * an order, the order's PDF invoice (the same invoice as Orders > Invoice /
 * "Send invoice") is emailed to every address in the list.
 *
 * Never throws: a failure is logged and never affects the order.
 */
class OrderInvoiceForwarder
{
    public function __construct(private readonly StoreMiscellaneousSettings $settings)
    {
    }

    /**
     * Sends the order's PDF invoice to the "Forward Order Invoices" list, in
     * the same request as the order confirmation.
     *
     * @return array<int, string> addresses the invoice was sent to
     */
    public function forward(Order $order, int $storeId): array
    {
        try {
            $settings = $this->settings->all($storeId);
            $recipients = $this->settings->invoiceForwardRecipients($storeId);
        } catch (\Throwable $e) {
            Log::error('Forwarded order invoice: settings could not be read', [
                'store_id' => $storeId,
                'error'    => $e->getMessage(),
            ]);

            return [];
        }

        $enabled = StoreMiscellaneousSettings::bool($settings['forwardOrderInvoices'] ?? false);

        if (!$enabled) {
            return [];
        }

        if ($order->is_draft) {
            Log::info('Forwarded order invoice skipped: draft order', [
                'store_id' => $storeId,
                'order'    => $order->order_number,
            ]);

            return [];
        }

        if ($recipients === []) {
            Log::warning('Forwarded order invoice skipped: no valid email address in the list', [
                'store_id' => $storeId,
                'order'    => $order->order_number,
                'value'    => $settings['invoiceEmailRecipient'] ?? null,
            ]);

            return [];
        }

        $sent = [];

        try {
            $order->loadMissing(['items.product.images', 'billingInformation', 'customer', 'payment']);

            $store = app(StoreIdentity::class)->storeModelForStoreId($storeId);
            $logoBase64 = $this->logoBase64($storeId);

            $pdf = Pdf::loadView('pdf.invoice', [
                'order'      => $order,
                'logoBase64' => $logoBase64,
                'store'      => $store,
            ]);

            foreach ($recipients as $email) {
                try {
                    Mail::to($email)->send(new PaymentInvoiceMail($order, $pdf, $logoBase64, $storeId));
                    $sent[] = $email;
                } catch (\Throwable $e) {
                    Log::error('Forwarded order invoice email failed', [
                        'store_id' => $storeId,
                        'order'    => $order->order_number,
                        'email'    => $email,
                        'error'    => $e->getMessage(),
                    ]);
                }
            }

            if ($sent !== []) {
                Log::info('Forwarded order invoice sent', [
                    'store_id' => $storeId,
                    'order'    => $order->order_number,
                    'emails'   => $sent,
                ]);

                try {
                    StoreLogService::orderEmail($order, 'Forwarded order invoice', implode(', ', $sent), null, []);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        } catch (\Throwable $e) {
            Log::error('Forwarded order invoice failed', [
                'store_id' => $storeId,
                'order'    => $order->order_number ?? null,
                'error'    => $e->getMessage(),
            ]);
        }

        return $sent;
    }

    /** The store logo as a data URI for the PDF (as the invoice download does). */
    private function logoBase64(int $storeId): ?string
    {
        $logoUrl = Logo::where('store_id', $storeId)->value('logo_url');

        if (!$logoUrl) {
            return null;
        }

        try {
            $content = @file_get_contents($logoUrl, false, stream_context_create([
                'http' => ['timeout' => 5],
                'https' => ['timeout' => 5],
            ]));

            if (!$content) {
                return null;
            }

            $extension = strtolower(pathinfo((string) parse_url($logoUrl, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'png');
            $mime = [
                'png'  => 'image/png',
                'jpg'  => 'image/jpeg',
                'jpeg' => 'image/jpeg',
                'webp' => 'image/webp',
                'svg'  => 'image/svg+xml',
            ][$extension] ?? 'image/png';

            return 'data:' . $mime . ';base64,' . base64_encode($content);
        } catch (\Throwable $e) {
            Log::warning('Invoice logo fetch failed: ' . $e->getMessage());

            return null;
        }
    }
}
