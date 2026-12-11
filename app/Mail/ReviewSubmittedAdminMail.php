<?php

namespace App\Mail;

use App\Models\Logo;
use App\Models\Review;
use Illuminate\Bus\Queueable;
use Illuminate\Queue\SerializesModels;

/**
 * To the store admin (Settings > Miscellaneous > Administrator's Email) when
 * a customer posts a product review on the storefront.
 */
class ReviewSubmittedAdminMail extends StoreMailable
{
    use Queueable, SerializesModels;

    public $review;
    public $productName;
    public $productUrl;
    public $logoUrl;
    public $storePath;
    public $store;
    public int $storeId;

    public function __construct(Review $review, int $storeId)
    {
        $this->review = $review;
        $this->storeId = $storeId;
        $this->store = $this->findStoreByLegacyId($storeId);
        $this->logoUrl = Logo::where('store_id', $storeId)->value('logo_url');
        $this->storePath = $this->storeUrl($this->store) ?? '#';

        $product = $review->product()->with('seo')->first();
        $this->productName = $product?->name ?? 'Product';

        $path = trim((string) ($product?->seo?->product_url ?? ''));
        $this->productUrl = $path !== '' && $this->storePath !== '#'
            ? rtrim($this->storePath, '/') . '/' . ltrim($path, '/')
            : null;
    }

    public function build()
    {
        return $this->setStoreSender($this->store)
            ->subject('New product review: ' . $this->productName . ' (' . (int) $this->review->rating . '/5)')
            ->view('emails.review-submitted-admin')
            ->with([
                'review'      => $this->review,
                'productName' => $this->productName,
                'productUrl'  => $this->productUrl,
                'logoUrl'     => $this->logoUrl,
                'storePath'   => $this->storePath,
                'store'       => $this->store,
            ]);
    }
}
