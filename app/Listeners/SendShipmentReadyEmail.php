<?php

namespace App\Listeners;

use App\Events\ShipmentCreated;
use App\Mail\ShipmentReadyMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Cache;

class SendShipmentReadyEmail
{
    public function handle(ShipmentCreated $event)
    {
        $shipment = $event->shipment;
        $order = $shipment->order;

        try {
            $email = $order->billingInformation->email ?? $order->email ?? null;
            $storeId = $order->store_id ?? null;

            if ($order && $email) {
                Mail::to($email)->send(new ShipmentReadyMail($shipment, $storeId));
                Cache::put('shipment_email_status_' . $shipment->store_id . '_' . $shipment->id, 'success', now()->addMinutes(1));
                \App\Services\StoreLogService::orderEmail($order, 'Shipment email', $email, null, ['user_id' => auth('sanctum')->id()]);
            } else {
                Cache::put('shipment_email_status_' . $shipment->store_id . '_' . $shipment->id, 'no_email', now()->addMinutes(1));
            }
        } catch (\Exception $e) {
            Cache::put('shipment_email_status_' . $shipment->store_id . '_' . $shipment->id, 'fail', now()->addMinutes(1));
            if (!empty($order)) {
                \App\Services\StoreLogService::orderEmail($order, 'Shipment email', $email ?? null, $e->getMessage(), ['user_id' => auth('sanctum')->id()]);
            }
        }
    }
}
