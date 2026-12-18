<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\AbandonedCartRecoveryController;
use App\Http\Controllers\api\Web\CheckoutFormDataController;
use App\Jobs\SendAbandonedCartSaverEmailJob;
use App\Mail\TransactionalTemplatedMail;
use App\Models\AbandonedCartEmailLog;
use App\Models\AbandonedCartEmailTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AbandonedCartEmailTestCase;

/**
 * Abandoned cart saver emails: edge cases of sending (draft carts, timing
 * windows, several shoppers, guest sessions, consent, coupons, mail
 * failures, changes after an email was queued), the recovery link, the
 * guest email capture and dashboard validation.
 *
 * @group mysql
 */
class AbandonedCartSaverEmailEdgeCasesTest extends AbandonedCartEmailTestCase
{
    // ------------------------------------------------------------ which carts

    public function test_draft_and_quote_carts_are_never_emailed(): void
    {
        $this->cart(['user_id' => $this->userId, 'isdraftcart' => 1], now()->subMinutes(90));
        $this->cart(['user_id' => $this->userId, 'quote_token' => 'quote-1'], now()->subMinutes(90));

        $this->assertSame(0, $this->runScheduler()['queued']);
        Mail::assertNothingSent();
    }

    public function test_only_the_latest_due_email_is_sent_within_its_window(): void
    {
        // 50 hours inactive: the 2 days email, not 1 hour or 1 day as well.
        $this->cart(['user_id' => $this->userId], now()->subHours(50));
        $this->assertSame(1, $this->runScheduler()['queued']);
        Mail::assertSent(TransactionalTemplatedMail::class, 1);
        $this->assertSame($this->templateId(2, 'day'), AbandonedCartEmailLog::firstOrFail()->template_id);

        // Without the 2 days email, 50 hours is past the 1 day email's
        // 24 hour window: nothing.
        DB::table('abandoned_cart_email_logs')->delete();
        AbandonedCartEmailTemplate::whereKey($this->templateId(2, 'day'))->update(['enabled' => false]);
        $this->assertSame(0, $this->runScheduler()['queued']);
    }

    public function test_new_cart_activity_starts_a_new_abandonment(): void
    {
        $this->cart(['user_id' => $this->userId], now()->subMinutes(61));
        $this->assertSame(1, $this->runScheduler()['queued']);

        // The shopper came back and changed the cart: the sequence restarts.
        DB::table('carts')->update(['updated_at' => now()->subMinutes(30)]);
        $this->assertSame(0, $this->runScheduler()['queued']);
        DB::table('carts')->update(['updated_at' => now()->subMinutes(65)]);
        $this->assertSame(1, $this->runScheduler()['queued']);
        Mail::assertSent(TransactionalTemplatedMail::class, 2);
    }

    public function test_each_shopper_gets_one_email_listing_all_their_items(): void
    {
        $gadgetId = DB::table('products')->insertGetId([
            'store_id' => self::STORE_ID, 'name' => 'Gadget', 'sku' => 'G-1', 'price' => 10.00,
            'current_stock' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $time = now()->subMinutes(61)->startOfSecond();

        // Customer: two rows.
        $this->cart(['user_id' => $this->userId], $time);
        $this->cart(['user_id' => $this->userId, 'product_id' => $gadgetId, 'quantity' => 1], $time);

        // Guest: one row saved with a quoted session, one normalized.
        $this->cart(['session_id' => '"guest-q"'], $time);
        $this->cart(['session_id' => 'guest-q', 'product_id' => $gadgetId, 'quantity' => 1], $time);
        DB::table('abandoned_cart_guest_emails')->insert([
            'store_id' => self::STORE_ID, 'session_id' => 'guest-q', 'email' => 'guest@example.test',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(2, $this->runScheduler()['queued']);
        Mail::assertSent(TransactionalTemplatedMail::class, 2);
        foreach (['ada@example.test', 'guest@example.test'] as $to) {
            Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo($to)
                && str_contains($mail->htmlBody, 'Widget')
                && str_contains($mail->htmlBody, 'Gadget')
                && str_contains($mail->htmlBody, '$60.00'));
        }

        $counts = array_column($this->body($this->controller()->index())['data']['templates'], 'emailsSent', 'id');
        $this->assertSame(2, $counts[$this->templateId(1, 'hour')]);
    }

    public function test_guest_consent_is_required_only_when_the_store_requires_it(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID, 'miscellaneous' => json_encode(['requireMarketingConsent' => true]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->cart(['session_id' => 'guest-c'], now()->subMinutes(61));

        $this->saveCheckoutForm('guest-c', ['billingFormData' => ['email' => 'c@example.test']]);
        $this->assertSame(0, $this->runScheduler()['queued']);

        $this->saveCheckoutForm('guest-c', ['email' => 'c@example.test', 'acceptsAbandonedCartEmails' => true]);
        $this->assertSame(1, $this->runScheduler()['queued']);
    }

    // ------------------------------------------------------------ coupons

    public function test_disabled_or_expired_coupons_are_left_out(): void
    {
        $this->controller()->index();
        $expired = $this->coupon('OLD10');
        DB::table('coupon_code')->where('id', $expired)->update(['expiration' => now()->subDays(2)->toDateString()]);
        AbandonedCartEmailTemplate::whereKey($this->templateId(1, 'hour'))->update(['coupon_code_id' => $expired]);
        $this->cart(['user_id' => $this->userId], now()->subMinutes(61));

        $this->assertSame(1, $this->runScheduler()['queued']);
        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => !str_contains($mail->htmlBody, 'OLD10')
            && !str_contains($mail->htmlBody, 'couponCode='));
        $this->assertNull(AbandonedCartEmailLog::firstOrFail()->coupon_code);

        $disabled = $this->coupon('OFF10');
        DB::table('coupon_code')->where('id', $disabled)->update(['enabled' => 0]);
        $this->assertNull(app(\App\Services\AbandonedCart\AbandonedCartEmailService::class)
            ->usableCoupon(\App\Models\CouponCode::find($disabled)));
    }

    // ------------------------------------------------------------ failures and changes after queueing

    public function test_a_failed_send_is_retried_by_a_later_run(): void
    {
        $this->cart(['user_id' => $this->userId], now()->subMinutes(61));

        $fake = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP is down'));
        $result = $this->runScheduler();
        $this->assertSame(0, $result['queued']);
        $this->assertSame(0, AbandonedCartEmailLog::count(), 'The reservation is released.');

        Mail::swap($fake);
        $this->assertSame(1, $this->runScheduler()['queued']);
        Mail::assertSent(TransactionalTemplatedMail::class, 1);
    }

    public function test_queued_email_is_skipped_when_things_change_before_it_is_sent(): void
    {
        $this->controller()->index();
        $time = now()->subMinutes(61)->startOfSecond();
        $this->cart(['user_id' => $this->userId], $time);

        // Template disabled meanwhile.
        $log = $this->queuedLog($time);
        AbandonedCartEmailTemplate::whereKey($log->template_id)->update(['enabled' => false]);
        $this->handleJob($log);
        $this->assertSame(AbandonedCartEmailLog::STATUS_SKIPPED, $log->fresh()->status);
        AbandonedCartEmailTemplate::whereKey($log->template_id)->update(['enabled' => true]);

        // Store switch turned off meanwhile.
        $log = $this->queuedLog($time, 'user:x1');
        DB::table('abandoned_cart_email_settings')->update(['enabled' => false]);
        $this->handleJob($log);
        $this->assertSame(AbandonedCartEmailLog::STATUS_SKIPPED, $log->fresh()->status);
        DB::table('abandoned_cart_email_settings')->update(['enabled' => true]);

        // Cart changed meanwhile.
        $log = $this->queuedLog($time->copy()->subMinute(), 'user:x2');
        $this->handleJob($log);
        $this->assertSame(AbandonedCartEmailLog::STATUS_SKIPPED, $log->fresh()->status);

        // Store has no storefront URL.
        DB::connection('central')->table('stores')->where('id', 1)->update(['base_url' => '']);
        $log = $this->queuedLog($time, 'user:x3');
        $this->handleJob($log);
        $this->assertSame(AbandonedCartEmailLog::STATUS_SKIPPED, $log->fresh()->status);

        Mail::assertNothingSent();
    }

    // ------------------------------------------------------------ recovery link

    public function test_recovery_link_for_customers_expiry_and_other_stores(): void
    {
        $this->cart(['user_id' => $this->userId], now()->subMinutes(61));
        $token = str_repeat('a', 48);
        $log = AbandonedCartEmailLog::create([
            'store_id' => self::STORE_ID, 'template_id' => 1, 'shopper_key' => 'user:' . $this->userId,
            'user_id' => $this->userId, 'email' => 'ada@example.test', 'cart_activity_at' => now(),
            'status' => AbandonedCartEmailLog::STATUS_SENT, 'token_hash' => hash('sha256', $token), 'sent_at' => now(),
        ]);

        $data = $this->body($this->recover($token))['data'];
        $this->assertSame('customer', $data['shopperType']);
        $this->assertNull($data['sessionId']);
        $this->assertTrue($data['requiresLogin']);
        $this->assertSame('ada@example.test', $data['email']);
        $this->assertNotNull($log->fresh()->clicked_at);

        $this->actingAs(User::on('tenant')->findOrFail($this->userId), 'sanctum');
        $this->assertFalse($this->body($this->recover($token))['data']['requiresLogin']);

        // Older than 30 days.
        $log->update(['sent_at' => now()->subDays(31)]);
        $this->assertSame(404, $this->recover($token)->getStatusCode());

        // Another store's link.
        $log->update(['sent_at' => now(), 'store_id' => 9]);
        $this->assertSame(404, $this->recover($token)->getStatusCode());

        // Malformed token.
        $this->assertSame(404, $this->recover('short')->getStatusCode());
    }

    public function test_recovery_link_reports_a_cart_that_is_gone(): void
    {
        $token = str_repeat('b', 48);
        AbandonedCartEmailLog::create([
            'store_id' => self::STORE_ID, 'template_id' => 1, 'shopper_key' => 'guest:gone',
            'session_id' => 'gone', 'email' => 'g@example.test', 'cart_activity_at' => now(),
            'status' => AbandonedCartEmailLog::STATUS_SENT, 'token_hash' => hash('sha256', $token), 'sent_at' => now(),
        ]);

        $data = $this->body($this->recover($token))['data'];
        $this->assertFalse($data['cartAvailable']);
        $this->assertSame([], $data['items']);
    }

    // ------------------------------------------------------------ guest email capture

    public function test_checkout_form_save_is_unchanged_for_odd_input_and_customers(): void
    {
        // Invalid or non-string emails are ignored, the save still succeeds.
        foreach ([['email' => 'not-an-email'], ['email' => ['x' => 1]], ['acceptsAbandonedCartEmails' => 'maybe']] as $extra) {
            $response = $this->saveCheckoutForm('guest-x', $extra + ['billingFormData' => ['firstName' => 'X']]);
            $this->assertSame(200, $response->getStatusCode());
        }
        $this->assertSame(0, DB::table('abandoned_cart_guest_emails')->count());

        // Consent is kept when a later save does not send it.
        $this->saveCheckoutForm('guest-x', ['billingFormData' => ['email' => 'x@example.test', 'acceptsAbandonedCartEmails' => true]]);
        $this->saveCheckoutForm('guest-x', ['billingFormData' => ['email' => 'x2@example.test']]);
        $row = DB::table('abandoned_cart_guest_emails')->first();
        $this->assertSame('x2@example.test', $row->email);
        $this->assertSame(1, (int) $row->marketing_consent);

        // A signed-in customer's save stores nothing here.
        $this->actingAs(User::on('tenant')->findOrFail($this->userId), 'sanctum');
        $this->saveCheckoutForm(null, ['billingFormData' => ['email' => 'ada@example.test']]);
        $this->assertSame(1, DB::table('abandoned_cart_guest_emails')->count());
    }

    // ------------------------------------------------------------ dashboard validation

    public function test_dashboard_validation_and_store_isolation(): void
    {
        $this->controller()->index();
        $id = $this->templateId(1, 'hour');
        $put = fn (array $body) => $this->controller()->update($this->request('PUT', '/', $body), $id);

        $this->assertSame(422, $put(['sendInValue' => 11, 'sendInUnit' => 'day'])->getStatusCode());
        $this->assertSame(422, $put(['sendInValue' => 0])->getStatusCode());
        $this->assertSame(422, $put(['sendInUnit' => 'week'])->getStatusCode());
        $this->assertSame(200, $put(['sendInValue' => 10, 'sendInUnit' => 'day'])->getStatusCode());
        $this->assertSame(200, $put(['sendInValue' => 23, 'sendInUnit' => 'hour'])->getStatusCode());

        $this->assertSame(422, $put(['couponCode' => 'NOPE'])->getStatusCode());
        $otherStoreCoupon = DB::table('coupon_code')->insertGetId([
            'store_id' => 9, 'couponCode' => 'OTHER', 'couponName' => 'Other', 'discountType' => 'percentage_discount',
            'discountAmount' => '5', 'enabled' => 1, 'appliesToProducts' => 0, 'appliesToCategories' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertSame(422, $put(['couponCodeId' => $otherStoreCoupon])->getStatusCode());
        $this->assertSame(200, $put(['couponCode' => ''])->getStatusCode());

        $this->assertSame(422, $put(['phrases' => [['phraseName' => '1bad', 'phraseValue' => 'x']]])->getStatusCode());
        $this->assertSame(422, $put(['phrases' => [
            ['phraseName' => 'dup', 'phraseValue' => 'a'], ['phraseName' => 'dup', 'phraseValue' => 'b'],
        ]])->getStatusCode());
        $foreignPhrase = DB::table('abandoned_cart_email_phrases')->where('template_id', '!=', $id)->value('id');
        $this->assertSame(422, $put(['phrases' => [['id' => $foreignPhrase, 'phraseName' => 'title', 'phraseValue' => 'x']]])->getStatusCode());

        // Phrase delete.
        $phraseId = DB::table('abandoned_cart_email_phrases')->where('template_id', $id)->where('phrase_name', 'closing')->value('id');
        $this->assertSame(200, $this->controller()->deletePhrase($id, $phraseId)->getStatusCode());
        $this->assertSame(404, $this->controller()->deletePhrase($id, $phraseId)->getStatusCode());

        // Another store's template is not visible.
        $foreign = AbandonedCartEmailTemplate::create([
            'store_id' => 9, 'send_in_value' => 1, 'send_in_unit' => 'hour', 'enabled' => true,
        ]);
        $this->assertSame(404, $this->controller()->show($foreign->id)->getStatusCode());
        $this->assertSame(404, $this->controller()->destroy($foreign->id)->getStatusCode());
        $this->assertNotNull(AbandonedCartEmailTemplate::find($foreign->id));

        // Required fields.
        $this->assertSame(422, $this->controller()->store($this->request('POST', '/', []))->getStatusCode());
        $this->assertSame(422, $this->controller()->updateSettings($this->request('PUT', '/', []))->getStatusCode());
        $this->assertSame(422, $this->controller()->sendTest($this->request('POST', '/', ['to' => 'nope']), $id)->getStatusCode());
        Mail::assertNothingSent();
    }

    public function test_default_preview_and_coupon_browser(): void
    {
        $this->coupon('SPRING');
        $this->coupon('SUMMER');

        $coupons = $this->body($this->controller()->coupons($this->request('GET', '/', ['search' => 'SPR'])));
        $this->assertSame(['SPRING'], array_column($coupons['data'], 'code'));
        $this->assertSame('active', $coupons['data'][0]['status']);

        $preview = $this->body($this->controller()->preview($this->request('POST', '/', [
            'couponCodeId' => $coupons['data'][0]['id'],
        ])))['data'];
        $this->assertSame('Complete your purchase at Alpha Store', $preview['subject']);
        $this->assertStringContainsString('SPRING', $preview['html']);
        $this->assertStringContainsString('Complete Your Order', $preview['text']);

        $variables = $this->body($this->controller()->variables())['data'];
        $this->assertContains('recoveryUrl', array_column($variables['variables'], 'name'));
        $this->assertContains('completeOrder', array_column($variables['defaultPhrases'], 'phraseName'));
    }

    // ------------------------------------------------------------ helpers

    private function templateId(int $value, string $unit): int
    {
        $this->controller()->index();

        return (int) AbandonedCartEmailTemplate::where('store_id', self::STORE_ID)
            ->where('send_in_value', $value)->where('send_in_unit', $unit)->value('id');
    }

    private function queuedLog($activity, ?string $shopperKey = null): AbandonedCartEmailLog
    {
        return AbandonedCartEmailLog::create([
            'store_id' => self::STORE_ID, 'template_id' => $this->templateId(1, 'hour'),
            'shopper_key' => $shopperKey ?? 'user:' . $this->userId, 'user_id' => $this->userId,
            'email' => 'ada@example.test', 'cart_activity_at' => $activity,
            'status' => AbandonedCartEmailLog::STATUS_QUEUED,
        ]);
    }

    private function handleJob(AbandonedCartEmailLog $log): void
    {
        app()->call([new SendAbandonedCartSaverEmailJob(self::STORE_HASH, self::STORE_ID, $log->id), 'handle']);
    }

    private function recover(string $token)
    {
        return app(AbandonedCartRecoveryController::class)->recover(
            $this->request('GET', '/api/web/abandoned-cart/recover', ['token' => $token])
        );
    }

    private function saveCheckoutForm(?string $session, array $body)
    {
        return app(CheckoutFormDataController::class)->store($this->request(
            'POST', '/api/web/checkout-form/save', $body, $session ? ['X-Session-ID' => $session] : []
        ));
    }
}
