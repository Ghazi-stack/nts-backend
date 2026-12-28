<?php

namespace App\Services\GiftCertificates;

use App\Models\CartGiftCertificate;
use App\Models\Currency;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateEntry;
use App\Models\GiftCertificateSetting;
use App\Models\Order;
use App\Models\Payment;
use App\Services\CurrencyPrecision;
use App\Services\StoreMailSender;
use App\Services\TransactionalEmailService;
use App\Support\StoreFormat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Buying and redeeming gift certificates, like BigCommerce.
 *
 * Bought: the order creates each certificate as "pending". It becomes
 * "active", and is emailed to its recipient, once the order's payment is
 * captured and the order reaches a paid status (ACTIVE_ORDER_STATUSES).
 * Redeemed: by code at checkout, in its own currency; what is left stays on
 * the certificate. Turning purchases off never stops redemption.
 */
class GiftCertificateService
{
    public const ACTIVE_ORDER_STATUSES = [
        'Completed', 'Awaiting Fulfillment', 'Awaiting Pickup', 'Awaiting Shipment', 'Partially Shipped', 'Shipped',
    ];

    public const MSG_INVALID = 'This gift certificate code is not valid.';
    public const MSG_NOT_ACTIVE = 'This gift certificate cannot be used yet.';
    public const MSG_DISABLED = 'This gift certificate is disabled.';
    public const MSG_EXPIRED = 'This gift certificate has expired.';
    public const MSG_EMPTY = 'This gift certificate has no balance left.';

    // ------------------------------------------------------------ settings

    public function setting(int $storeId, string $currencyCode): GiftCertificateSetting
    {
        return GiftCertificateSetting::query()->where('store_id', $storeId)->where('currency_code', strtoupper($currencyCode))->first()
            ?? new GiftCertificateSetting(['store_id' => $storeId, 'currency_code' => strtoupper($currencyCode)]);
    }

    /** The currencies a store can charge in, default first. */
    public function currencies(int $storeId): Collection
    {
        return Currency::query()->where('store_id', $storeId)->where('enabled', true)
            ->where(fn ($query) => $query->where('is_default', true)->orWhere('is_transactional', true))
            ->orderByDesc('is_default')->orderBy('id')->get();
    }

    // ------------------------------------------------------------ redeeming

    public static function normalizeCode(mixed $code): string
    {
        return is_scalar($code) ? strtoupper(trim((string) $code)) : '';
    }

    public function find(int $storeId, mixed $code): ?GiftCertificate
    {
        $code = self::normalizeCode($code);

        return $code === '' ? null : GiftCertificate::query()->where('store_id', $storeId)->where('code', $code)->first();
    }

    /** Why a certificate cannot pay in this currency now; null when it can. */
    public function problem(?GiftCertificate $certificate, ?string $currencyCode = null): ?string
    {
        if (!$certificate) {
            return self::MSG_INVALID;
        }

        return match (true) {
            $certificate->status === 'disabled' => self::MSG_DISABLED,
            (float) $certificate->balance <= 0 => self::MSG_EMPTY,
            $certificate->currentStatus() === 'expired' => self::MSG_EXPIRED,
            $certificate->status !== 'active' => self::MSG_NOT_ACTIVE,
            $currencyCode !== null && strtoupper($currencyCode) !== strtoupper($certificate->currency_code)
                => "This gift certificate can only be used for orders in {$certificate->currency_code}.",
            default => null,
        };
    }

    /**
     * What the codes pay of an amount, in the order they were entered. With
     * $lock (inside the checkout transaction) the balances are read under a
     * row lock, so two checkouts never spend the same balance.
     *
     * @return array{error: ?string, code: ?string, total: float, rows: array<int, array{certificate: GiftCertificate, amount: float}>}
     */
    public function quote(int $storeId, array $codes, string $currencyCode, float $amount, int $decimals, bool $lock = false): array
    {
        $rows = [];
        $total = 0.0;
        $codes = array_values(array_unique(array_filter(array_map([self::class, 'normalizeCode'], $codes))));
        // Locked in id order, so two checkouts never wait for each other.
        $certificates = $codes === [] ? collect() : GiftCertificate::query()->where('store_id', $storeId)->whereIn('code', $codes)
            ->orderBy('id')->when($lock, fn ($query) => $query->lockForUpdate())->get()->keyBy('code');

        foreach ($codes as $code) {
            $certificate = $certificates->get($code);
            if ($problem = $this->problem($certificate, $currencyCode)) {
                return ['error' => $problem, 'code' => $code, 'total' => 0.0, 'rows' => []];
            }
            $pays = min(floor((float) $certificate->balance * 10 ** $decimals + 0.000001) / 10 ** $decimals, round($amount - $total, $decimals));
            $rows[] = ['certificate' => $certificate, 'amount' => max(0.0, round($pays, $decimals))];
            $total = round($total + max(0.0, $pays), $decimals);
        }

        return ['error' => null, 'code' => null, 'total' => $total, 'rows' => $rows];
    }

    /** Takes the quoted (locked) amounts off the certificates for an order. */
    public function redeem(array $rows, Order $order): void
    {
        foreach ($rows as ['certificate' => $certificate, 'amount' => $amount]) {
            if ($amount <= 0) {
                continue;
            }
            $certificate->balance = max(0.0, round((float) $certificate->balance - $amount, 6));
            $certificate->save();
            $this->entry($certificate, 'redeemed', -$amount, $order);
        }
    }

    // ------------------------------------------------------------ buying

    /** The shopper's certificates in the cart. */
    public function cartQuery(int $storeId, ?int $userId, array $sessionValues)
    {
        return CartGiftCertificate::query()->where('store_id', $storeId)
            ->where(fn ($query) => $userId
                ? $query->where('user_id', $userId)
                : $query->whereNull('user_id')->whereIn('session_id', $sessionValues ?: ['']))
            ->orderBy('id');
    }

    /**
     * Whether the cart certificates can be bought now in this currency
     * (the settings may have changed since they were added).
     */
    public function purchaseProblem(int $storeId, Collection $items, string $currencyCode): ?string
    {
        $setting = $this->setting($storeId, $currencyCode);
        foreach ($items as $item) {
            if (strtoupper($item->currency_code) !== strtoupper($currencyCode)) {
                return "A gift certificate in your cart is in {$item->currency_code}. Remove it or check out in that currency.";
            }
            if (!$setting->is_enabled) {
                return 'Gift certificates are not available in this store.';
            }
            if (!$setting->allows((float) $item->amount)) {
                return 'The amount of a gift certificate in your cart is no longer available.';
            }
        }

        return null;
    }

    /** Creates the bought certificates (pending) and empties them from the cart. */
    public function issue(Order $order, Collection $items): void
    {
        $setting = $this->setting((int) $order->store_id, (string) $order->currency_code);
        foreach ($items as $item) {
            $certificate = GiftCertificate::create([
                'store_id'          => $order->store_id,
                'code'              => $this->newCode((int) $order->store_id),
                'amount'            => $item->amount,
                'balance'           => $item->amount,
                'currency_code'     => $item->currency_code,
                'status'            => 'pending',
                'sender_name'       => $item->sender_name,
                'sender_email'      => $item->sender_email,
                'recipient_name'    => $item->recipient_name,
                'recipient_email'   => $item->recipient_email,
                'message'           => $item->message,
                'template'          => $item->template,
                'order_number'      => $order->order_number,
                'purchase_order_id' => $order->id,
                'expires_at'        => $setting->expiryDate(),
            ]);
            $this->entry($certificate, 'issued', (float) $item->amount, $order);
            $item->delete();
        }
        $this->activateFor($order);
    }

    /** Activates and emails an order's pending certificates once it is paid. */
    public function activateFor(Order $order): void
    {
        if ($order->is_draft || !in_array($order->status, self::ACTIVE_ORDER_STATUSES, true)) {
            return;
        }
        // An offline order has no gateway payment: its status says it is paid.
        $payment = Payment::query()->where('order_id', $order->id)->latest('id')->value('payment_status');
        if ($payment !== null && $payment !== 'completed') {
            return;
        }

        foreach (GiftCertificate::query()->where('purchase_order_id', $order->id)->where('status', 'pending')->get() as $certificate) {
            // Only one request changes it from pending, so only one emails it.
            $changed = GiftCertificate::query()->whereKey($certificate->id)->where('status', 'pending')->update(['status' => 'active']);
            if (!$changed) {
                continue;
            }
            $certificate->refresh();
            $this->entry($certificate, 'status_active', 0, $order);
            DB::connection('tenant')->afterCommit(fn () => $this->email($certificate));
        }
    }

    /** Emails the certificate to its recipient. Never throws. */
    public function email(GiftCertificate $certificate): bool
    {
        $to = trim((string) $certificate->recipient_email);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            $storeId = (int) $certificate->store_id;
            $emails = app(TransactionalEmailService::class);
            $context = function () use ($certificate, $emails, $storeId) {
                $base = $emails->storeContext($storeId);

                return array_replace_recursive($base, [
                    'customer' => ['name' => (string) $certificate->recipient_name, 'first_name' => strtok((string) $certificate->recipient_name, ' ') ?: '', 'email' => (string) $certificate->recipient_email],
                    'from'     => (string) $certificate->sender_name,
                    'gift'     => [
                        'from_name'   => (string) $certificate->sender_name,
                        'from_email'  => (string) $certificate->sender_email,
                        'amount'      => GiftCertificateTemplates::money($certificate, (float) $certificate->amount),
                        'code'        => (string) $certificate->code,
                        'message'     => (string) $certificate->message,
                        'expiry_date' => $certificate->expires_at ? (string) StoreFormat::date($certificate->expires_at, $storeId) : '',
                    ],
                    'links'    => ['redeem' => rtrim((string) ($base['store']['url'] ?? ''), '/') . '/gift-certificates'],
                ]);
            };
            $rendered = $emails->renderForMail($storeId, 'gift_certificate_recipient', $context)
                ?? $emails->renderDefaultForMail($storeId, 'gift_certificate_recipient', $context);
            if ($rendered === null) {
                return false;
            }

            app(StoreMailSender::class)->send($storeId, $to, $rendered, $rendered['headers'] ?? [], [$this->attachment($certificate)]);
            $certificate->forceFill(['emailed_at' => now()])->save();

            return true;
        } catch (\Throwable $e) {
            Log::error('Gift certificate email failed', ['gift_certificate_id' => $certificate->id, 'store_id' => $certificate->store_id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** The printable certificate: a PDF, or the HTML itself if it cannot be made. */
    private function attachment(GiftCertificate $certificate): array
    {
        $html = app(GiftCertificateTemplates::class)->render($certificate);
        try {
            return [
                'data' => \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->setPaper('a4')->output(),
                'name' => 'gift-certificate.pdf',
                'mime' => 'application/pdf',
            ];
        } catch (\Throwable $e) {
            return ['data' => $html, 'name' => 'gift-certificate.html', 'mime' => 'text/html'];
        }
    }

    // ------------------------------------------------------------ shared

    /** An unguessable code without look-alike characters. */
    public function newCode(int $storeId): string
    {
        $letters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $code = '';
            for ($i = 0; $i < 16; $i++) {
                $code .= ($i > 0 && $i % 4 === 0 ? '-' : '') . $letters[random_int(0, strlen($letters) - 1)];
            }
        } while (GiftCertificate::query()->where('store_id', $storeId)->where('code', $code)->exists());

        return $code;
    }

    private function entry(GiftCertificate $certificate, string $event, float $amount, Order $order): void
    {
        GiftCertificateEntry::create([
            'store_id' => $certificate->store_id, 'gift_certificate_id' => $certificate->id, 'event' => $event,
            'amount' => $amount, 'balance_after' => $certificate->balance, 'order_id' => $order->id,
        ]);
    }

    /** @return array{decimals: int, code: string}|null the store currency to buy in; default when not given */
    public function currency(int $storeId, ?string $code): ?array
    {
        $currencies = $this->currencies($storeId);
        $currency = $code ? $currencies->first(fn ($row) => strtoupper($row->code) === strtoupper($code)) : $currencies->first();

        return $currency ? ['code' => strtoupper($currency->code), 'decimals' => app(CurrencyPrecision::class)->decimals($storeId, $currency->code)] : null;
    }
}
