<?php

namespace App\Observers;

use App\Models\Order;
use App\Models\Payment;
use App\Services\GiftCertificates\GiftCertificateService;
use Illuminate\Support\Facades\Log;

/**
 * Activates (and emails) the gift certificates bought with an order when its
 * status or its payment says it is paid. Never stops the status change.
 */
class GiftCertificateActivationObserver
{
    public function saved(Order|Payment $model): void
    {
        if (!$model->wasChanged($model instanceof Order ? 'status' : 'payment_status')) {
            return;
        }

        try {
            $order = $model instanceof Order ? $model : Order::query()->find($model->order_id);
            if ($order && (float) ($order->getAttributes()['gift_certificate_purchases'] ?? 0) > 0) {
                app(GiftCertificateService::class)->activateFor($order);
            }
        } catch (\Throwable $e) {
            Log::error('Gift certificates of an order could not be activated', ['model' => $model::class, 'id' => $model->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
