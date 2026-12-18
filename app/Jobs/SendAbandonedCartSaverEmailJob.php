<?php

namespace App\Jobs;

use App\Mail\TransactionalTemplatedMail;
use App\Models\AbandonedCartEmailLog;
use App\Models\AbandonedCartEmailTemplate;
use App\Services\AbandonedCart\AbandonedCartEmailContext;
use App\Services\AbandonedCart\AbandonedCartEmailScheduler;
use App\Services\AbandonedCart\AbandonedCartEmailService;
use App\Services\TenantCredentialResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one abandoned cart saver email reserved by AbandonedCartEmailScheduler
 * (an abandoned_cart_email_logs row in "queued" status).
 *
 * Before sending it checks again that the store switch and the template are
 * still on and that the cart is unchanged (same last activity), so a shopper
 * who came back or ordered in the meantime gets nothing. A failed send is
 * retried; after the last try the reservation is removed so a later
 * scheduler run can send it again (within the template's grace window).
 */
class SendAbandonedCartSaverEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 120;

    public $tries = 3;

    public function __construct(
        public string $storeHash,
        public int $storeId,
        public int $logId
    ) {}

    public function handle(
        TenantCredentialResolver $tenantResolver,
        AbandonedCartEmailService $service,
        AbandonedCartEmailScheduler $scheduler
    ): void {
        // runForStoreHash restores the previous tenant connection afterwards,
        // so this also works on the sync queue inside the scheduler's loop.
        $tenantResolver->runForStoreHash($this->storeHash, function (object $storeRecord) use ($service, $scheduler) {
            if ((int) ($storeRecord->legacy_store_id ?? $storeRecord->id) !== $this->storeId) {
                throw new \RuntimeException('Tenant store ID does not match the queued abandoned cart email.');
            }

            $log = AbandonedCartEmailLog::where('id', $this->logId)
                ->where('store_id', $this->storeId)
                ->first();

            if (!$log || $log->status !== AbandonedCartEmailLog::STATUS_QUEUED) {
                return;
            }

            $template = AbandonedCartEmailTemplate::with(['phrases', 'coupon'])
                ->ofStore($this->storeId)
                ->find($log->template_id);

            if (!$template || !$template->enabled || !$service->settings($this->storeId)->enabled) {
                $this->skip($log, 'Template or abandoned cart emails disabled.');
                return;
            }

            $carts = $scheduler->cartRows($this->storeId, $log->user_id, $log->session_id);
            $lastActivity = $carts->max('updated_at');

            if ($carts->isEmpty() || !$lastActivity || !$lastActivity->equalTo($log->cart_activity_at)) {
                $this->skip($log, 'Cart changed or emptied since the email was queued.');
                return;
            }

            $storeUrl = AbandonedCartEmailContext::store($this->storeId)['url'];
            if ($storeUrl === '') {
                $this->skip($log, 'Store has no storefront URL.');
                Log::warning('Abandoned cart saver email skipped: store base URL is missing.', [
                    'store_id' => $this->storeId,
                ]);
                return;
            }

            $recipient = $scheduler->recipient($this->storeId, [
                'userId'    => $log->user_id,
                'sessionId' => $log->session_id,
            ], false);

            $coupon = $service->usableCoupon($template->coupon);
            $token = Str::random(48);
            $recoveryUrl = $storeUrl . '/cart/recover?token=' . $token
                . ($coupon ? '&couponCode=' . rawurlencode((string) $coupon->couponCode) : '');

            $rendered = $service->render(
                $template->subject,
                $template->body_html,
                $service->phraseMap($template),
                AbandonedCartEmailContext::forCart(
                    $this->storeId,
                    $carts,
                    $log->email,
                    $recipient['name'] ?? '',
                    $coupon,
                    $recoveryUrl
                )
            );

            $log->update([
                'token_hash'  => hash('sha256', $token),
                'coupon_code' => $coupon?->couponCode,
            ]);

            Mail::to($log->email)->send(new TransactionalTemplatedMail(
                $rendered['subject'],
                $rendered['html'],
                $rendered['text'],
                [],
                storeId: $this->storeId
            ));

            $log->update([
                'status'  => AbandonedCartEmailLog::STATUS_SENT,
                'sent_at' => now(),
                'error'   => null,
            ]);
        });
    }

    /** After the last try: remove the reservation so a later run can retry. */
    public function failed(?Throwable $exception): void
    {
        try {
            app(TenantCredentialResolver::class)->runForStoreHash($this->storeHash, function () {
                AbandonedCartEmailLog::where('id', $this->logId)
                    ->where('store_id', $this->storeId)
                    ->where('status', AbandonedCartEmailLog::STATUS_QUEUED)
                    ->delete();
            });
        } catch (Throwable $e) {
            report($e);
        }

        if ($exception) {
            report($exception);
        }
    }

    private function skip(AbandonedCartEmailLog $log, string $reason): void
    {
        $log->update([
            'status' => AbandonedCartEmailLog::STATUS_SKIPPED,
            'error'  => $reason,
        ]);
    }
}
