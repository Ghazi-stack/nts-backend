<?php

namespace App\Http\Controllers\api\Web;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\Currency;
use App\Models\Product;
use App\Models\Promotion;
use App\Services\Catalog\PriceContext;
use App\Services\Checkout\CheckoutAdjustments;
use App\Services\CheckoutPricing;
use App\Services\CurrencyConverter;
use App\Services\ProductPricing;
use App\Services\Promotions\PromotionResult;
use App\Support\ApiCase;
use App\Support\GuestSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Promotions the storefront shows: the cart's discounts, banners and featured promotions. */
class PromotionController extends Controller
{
    private const PAGES = ['home', 'product', 'cart', 'checkout'];

    /**
     * GET /api/web/promotions?page=home|product|cart|checkout&currencyCode=
     * What the shopper's current cart gets, and the banners for the page.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['page' => 'nullable|in:' . implode(',', self::PAGES), 'currencyCode' => 'nullable|string|size:3']);
        $storeId = (int) current_store_id();
        $currency = Currency::query()->where('store_id', $storeId)->where('enabled', true)
            ->when($validated['currencyCode'] ?? null, fn ($query, $code) => $query->where('code', strtoupper($code)), fn ($query) => $query->where('is_default', true))
            ->first();
        if (!$currency) {
            return response()->json(['status' => false, 'message' => 'Currency not found.'], 404);
        }
        PriceContext::useCurrency((string) $currency->code);
        $user = auth('sanctum')->user();
        $result = app(CheckoutAdjustments::class)->promotions(
            $storeId, $currency, app(CheckoutPricing::class)->exchangeRate($currency), app(CurrencyConverter::class)->decimals($currency),
            $this->cartLines($request, $storeId, $currency, $user?->id), [], ['userId' => $user?->id, 'email' => $user?->email]
        );

        return response()->json(['status' => true, 'data' => CheckoutAdjustments::promotionPayload($result) + [
            'currencyCode' => $currency->code,
            'featured'     => $this->featured($storeId, (string) $currency->code),
            'banners'      => $this->banners($storeId, $result, $validated['page'] ?? null, $currency),
        ]]);
    }

    private function cartLines(Request $request, int $storeId, Currency $currency, ?int $userId): array
    {
        $sessions = GuestSession::lookupValuesFromRequest($request);
        if (!$userId && $sessions === []) {
            return [];
        }
        $rows = Cart::query()->where('store_id', $storeId)
            ->where(fn ($query) => $userId ? $query->where('user_id', $userId) : $query->whereNull('user_id')->whereIn('session_id', $sessions))
            ->where(fn ($query) => $query->whereNull('isdraftcart')->orWhere('isdraftcart', 0))
            ->get(['product_id', 'quantity']);
        $products = Product::query()->where('store_id', $storeId)->whereIn('id', $rows->pluck('product_id'))->get()->keyBy('id');
        $quantities = ProductPricing::quantities($rows->map(fn ($row) => ['product_id' => $row->product_id, 'quantity' => $row->quantity])->all());

        return $rows->filter(fn ($row) => $products->has($row->product_id))->map(fn ($row) => [
            'product_id' => (int) $row->product_id,
            'quantity'   => (int) $row->quantity,
            'price'      => (float) app(CheckoutPricing::class)->line($products[$row->product_id], (int) $row->quantity, $currency, $quantities[$row->product_id] ?? null)['convertedPrice'],
        ])->values()->all();
    }

    /** Up to 5 featured promotions, by priority. */
    private function featured(int $storeId, string $currencyCode): array
    {
        return $this->active($storeId)->where('is_featured', true)
            ->filter(fn (Promotion $promotion) => filled($promotion->featured_message)
                && in_array(strtoupper((string) $promotion->currency), ['', 'ANY', '*', strtoupper($currencyCode)], true))
            ->sortBy(fn (Promotion $promotion) => [$promotion->priority > 0 ? 0 : 1, $promotion->priority, $promotion->id])
            ->take(5)
            ->map(fn (Promotion $promotion) => ['id' => $promotion->id, 'name' => $promotion->display_name ?: $promotion->name, 'message' => $promotion->featured_message])
            ->values()->all();
    }

    /** One banner per promotion, by how far the cart is. */
    private function banners(int $storeId, PromotionResult $result, ?string $page, Currency $currency): array
    {
        $applied = collect($result->applied)->keyBy('id');
        $banners = [];
        foreach ($this->active($storeId) as $promotion) {
            // With a cart, only promotions this shopper can get.
            $stage = $result->stages[$promotion->id] ?? null;
            if ($stage === null && $result->stages !== []) {
                continue;
            }
            $progress = $stage['progress'] ?? [];
            $type = match (true) {
                !empty($progress['applied']) => Promotion::BANNER_CONGRATULATIONS,
                !empty($progress['rewardMissing']) => Promotion::BANNER_ELIGIBILITY,
                ($progress['matched'] ?? 0) > 0 => Promotion::BANNER_UPSELL,
                default => Promotion::BANNER_AVAILABILITY,
            };
            foreach ((array) $promotion->banners as $banner) {
                $banner = is_array($banner) ? ApiCase::camelInput($banner) : [];
                $pages = (array) ($banner['pages'] ?? []);
                $message = trim((string) ($banner['message'] ?? ''));
                if (($banner['type'] ?? null) !== $type || $message === '' || ($page !== null && $pages !== [] && !in_array($page, $pages, true))) {
                    continue;
                }
                $amount = fn (string $key) => isset($progress[$key])
                    ? (($progress['unit'] ?? 'value') === 'quantity' ? (string) (int) $progress[$key] : app(CurrencyConverter::class)->format($progress[$key], $currency))
                    : '';
                $row = $applied->get($promotion->id);
                $banners[] = [
                    'promotionId' => $promotion->id,
                    'type'        => $type,
                    'pages'       => array_values($pages),
                    'message'     => strtr($message, [
                        '%%condition.required%%'      => $amount('required'),
                        '%%condition.matched%%'       => $amount('matched'),
                        '%%condition.remaining%%'     => $amount('remaining'),
                        '%%action.discount.applied%%' => $row ? app(CurrencyConverter::class)->format($row['discount'] + $row['shippingDiscount'], $currency) : '',
                    ]),
                ];
                break;
            }
        }

        return $banners;
    }

    private function active(int $storeId)
    {
        return $this->activePromotions ??= Promotion::query()->where('store_id', $storeId)
            ->where('kind', Promotion::KIND_AUTOMATIC)->where('status', Promotion::STATUS_ACTIVE)
            ->where(fn ($date) => $date->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($date) => $date->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            ->orderBy('id')->get();
    }

    private ?\Illuminate\Support\Collection $activePromotions = null;
}
