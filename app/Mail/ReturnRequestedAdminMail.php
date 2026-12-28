<?php

namespace App\Mail;

use App\Models\Logo;
use App\Models\Order;
use App\Models\ReturnRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;

/**
 * To the store admin (Settings > Miscellaneous > Administrator's Email) when
 * a customer submits a return request, if Settings > Returns "Send me an
 * email when I receive a new return request" is on.
 */
class ReturnRequestedAdminMail extends StoreMailable
{
    use Queueable, SerializesModels;

    public $returnRequest;
    public $order;
    public $lines;
    public $customerName;
    public $customerEmail;
    public $logoUrl;
    public $storePath;
    public $store;
    public int $storeId;

    /** Every return request of the submission (one per item line). */
    public array $returnRequests;

    /**
     * @param list<ReturnRequest> $returnRequests every request of the submission;
     *        empty means only $returnRequest
     */
    public function __construct(ReturnRequest $returnRequest, Order $order, int $storeId, array $returnRequests = [])
    {
        $this->returnRequests = $returnRequests ?: [$returnRequest];
        $this->returnRequest = $returnRequest;
        $this->order = $order;
        $this->storeId = $storeId;
        $this->store = $this->findStoreByLegacyId($storeId);
        $this->logoUrl = Logo::where('store_id', $storeId)->value('logo_url');
        $this->storePath = $this->storeUrl($this->store) ?? '#';

        $billing = $order->billingInformation;
        $this->customerName = trim(($billing?->first_name ?? '') . ' ' . ($billing?->last_name ?? '')) ?: 'Customer';
        $this->customerEmail = $billing?->email;

        $this->lines = [];
        foreach ($this->returnRequests as $request) {
            $request->loadMissing('items.orderItem.product');
            $lines = $request->items->isEmpty()
                ? $order->loadMissing('items.product')->items->map(fn ($item) => [
                    'name' => $item->product?->name ?? 'Item', 'sku' => $item->product?->sku, 'quantity' => (int) $item->quantity,
                ])->all()
                : $request->items->map(fn ($item) => [
                    'name' => $item->orderItem?->product?->name ?? 'Item', 'sku' => $item->orderItem?->product?->sku, 'quantity' => (int) $item->quantity,
                ])->all();
            array_push($this->lines, ...$lines);
        }
    }

    public function build()
    {
        $ids = implode(', ', array_map(fn ($r) => '#' . $r->id, $this->returnRequests));

        return $this->setStoreSender($this->store)
            ->subject((count($this->returnRequests) > 1 ? 'New return requests ' : 'New return request ') . $ids . ' for order #' . $this->order->order_number)
            ->view('emails.return-requested-admin')
            ->with([
                'returnRequest' => $this->returnRequest,
                'order'         => $this->order,
                'lines'         => $this->lines,
                'customerName'  => $this->customerName,
                'customerEmail' => $this->customerEmail,
                'logoUrl'       => $this->logoUrl,
                'storePath'     => $this->storePath,
                'store'         => $this->store,
            ]);
    }
}
