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
     * Forwards the invoice after the response was sent to the shopper, so
     * building the PDF never slows down checkout. In the console (commands,
     * queue jobs, tests) it is sent right away.
     */
    public function forwardAfterResponse(Order $order, int $storeId): void
    {
        if (app()->runningInConsole()) {
            $this->forward($order, $storeId);

            return;
        }

        app()->terminating(fn () => $this->forward($order, $storeId));
    }

    /**
     * @return array<int, string> addresses the invoice was sent to
     */
    public function forward(Order $order, int $storeId): array
    {
        if ($order->is_draft) {
            return [];
        }

        try {
            $recipients = $this->settings->invoiceForwardRecipients($storeId);
        } catch (\Throwable $e) {
            return [];
        }

        if ($recipients === []) {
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
                StoreLogService::orderEmail($order, 'Forwarded order invoice', implode(', ', $sent), null, []);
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
