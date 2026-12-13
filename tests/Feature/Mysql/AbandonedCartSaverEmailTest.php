<?php

namespace Tests\Feature\Mysql;

use App\Http\Controllers\api\Web\AbandonedCartRecoveryController;
use App\Http\Controllers\api\Web\CheckoutFormDataController;
use App\Mail\TransactionalTemplatedMail;
use App\Models\AbandonedCartEmailLog;
use App\Models\AbandonedCartEmailTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\AbandonedCartEmailTestCase;

/**
 * Abandoned cart saver emails: the dashboard API (switch, templates, phrases,
 * preview, test email) and the scheduler (due template, once per
 * abandonment, guests, consent, stop rules, coupon and recovery link).
 *
 * Controllers are invoked directly (auth/permission middleware is not
 * exercised).
 *
 * @group mysql
 */
class AbandonedCartSaverEmailTest extends AbandonedCartEmailTestCase
{
    // ------------------------------------------------------------ dashboard

    public function test_index_creates_the_three_default_templates_once(): void
    {
        $data = $this->body($this->controller()->index())['data'];

        $this->assertTrue($data['enabled']);
        $this->assertSame(3, $data['maxEnabledTemplates']);
        $this->assertSame(['1 hour', '1 day', '2 days'], array_column($data['templates'], 'sendInLabel'));
        $this->assertSame([true, true, true], array_column($data['templates'], 'enabled'));
        $this->assertSame([0, 0, 0], array_column($data['templates'], 'emailsSent'));
        $this->assertSame('Global (storefront defaults)', $data['scopes'][0]['name']);

        // Deleted defaults do not come back.
        foreach ($data['templates'] as $template) {
            $this->controller()->destroy($template['id']);
        }
        $this->assertSame([], $this->body($this->controller()->index())['data']['templates']);
    }

    public function test_at_most_three_templates_are_enabled(): void
    {
        $this->controller()->index();

        $response = $this->controller()->store($this->request('POST', '/', [
            'sendInValue' => 3, 'sendInUnit' => 'day', 'enabled' => true,
        ]));
        $this->assertSame(422, $response->getStatusCode());
        $this->assertStringContainsString('up to 3 emails', $this->body($response)['message']);

        // Created disabled, then enabled after another is disabled.
        $created = $this->body($this->controller()->store($this->request('POST', '/', [
            'sendInValue' => 3, 'sendInUnit' => 'day',
        ])))['data'];
        $this->assertFalse($created['enabled']);
        $this->assertNotEmpty($created['phrases']);

        $first = AbandonedCartEmailTemplate::where('send_in_unit', 'hour')->firstOrFail();
        $this->controller()->updateStatus($this->request('PATCH', '/', ['enabled' => false]), $first->id);
        $enabled = $this->controller()->updateStatus($this->request('PATCH', '/', ['enabled' => true]), $created['id']);
        $this->assertSame(200, $enabled->getStatusCode());
        $this->assertSame(3, AbandonedCartEmailTemplate::where('enabled', true)->count());
    }

    public function test_update_saves_settings_phrases_and_code_and_validates(): void
    {
        $this->controller()->index();
        $template = AbandonedCartEmailTemplate::where('send_in_unit', 'hour')->firstOrFail();
        $couponId = $this->coupon('COMEBACK10');

        $tooLong = $this->controller()->update($this->request('PUT', '/', ['sendInValue' => 24, 'sendInUnit' => 'hour']), $template->id);
        $this->assertSame(422, $tooLong->getStatusCode());

        $sameTime = $this->controller()->update($this->request('PUT', '/', ['sendInValue' => 1, 'sendInUnit' => 'day']), $template->id);
        $this->assertSame(422, $sameTime->getStatusCode());

        $subjectId = $template->phrases()->where('phrase_name', 'subject')->value('id');
        $saved = $this->body($this->controller()->update($this->request('PUT', '/', [
            'sendInValue' => 3,
            'sendInUnit'  => 'hour',
            'couponCode'  => 'COMEBACK10',
            'bodyHtml'    => "<p>{{lang 'hello'}} {{lang 'extra'}}</p>",
            'phrases'     => [
                ['id' => $subjectId, 'phraseName' => 'subject', 'phraseValue' => 'Still thinking, {{customer.firstName}}?'],
                ['phraseName' => 'extra', 'phraseValue' => 'Custom line'],
            ],
        ]), $template->id))['data'];

        $this->assertSame('3 hours', $saved['sendInLabel']);
        $this->assertSame($couponId, $saved['couponCodeId']);
        $this->assertSame('COMEBACK10', $saved['coupon']['code']);
        $phrases = array_column($saved['phrases'], 'phraseValue', 'phraseName');
        $this->assertSame('Still thinking, {{customer.firstName}}?', $phrases['subject']);
        $this->assertSame('Custom line', $phrases['extra']);

        $preview = $this->body($this->controller()->preview($this->request('POST', '/'), $template->id))['data'];
        $this->assertSame('Still thinking, Jane?', $preview['subject']);
        $this->assertStringContainsString('Hi Jane, Custom line', $preview['html']);

        // Unsaved editor values override the saved template.
        $preview = $this->body($this->controller()->preview($this->request('POST', '/', [
            'phrases' => [['phraseName' => 'extra', 'phraseValue' => 'Unsaved']],
        ]), $template->id))['data'];
        $this->assertStringContainsString('Unsaved', $preview['html']);

        $reset = $this->body($this->controller()->reset($template->id))['data'];
        $this->assertNotContains('extra', array_column($reset['phrases'], 'phraseName'));
        $this->assertStringContainsString("{{lang 'completeOrder'}}", $reset['bodyHtml']);
    }

    public function test_duplicate_is_disabled_and_test_email_is_sent(): void
    {
        $this->controller()->index();
        $template = AbandonedCartEmailTemplate::where('send_in_unit', 'hour')->firstOrFail();

        $copy = $this->body($this->controller()->duplicate($template->id))['data'];
        $this->assertFalse($copy['enabled']);
        $this->assertSame('1 hour', $copy['sendInLabel']);
        $this->assertCount($template->phrases()->count(), $copy['phrases']);

        $response = $this->controller()->sendTest($this->request('POST', '/', ['to' => 'owner@example.test']), $template->id);
        $this->assertSame(200, $response->getStatusCode());
        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('owner@example.test')
            && $mail->subjectLine === 'Complete your purchase at Alpha Store'
            && str_contains($mail->htmlBody, 'Sample Product'));
    }

    // ------------------------------------------------------------ sending

    public function test_customer_gets_the_due_email_once_per_abandonment(): void
    {
        $this->cart(['user_id' => $this->userId], now()->subMinutes(30));
        $this->assertSame(0, $this->runScheduler()['queued']);

        DB::table('carts')->update(['updated_at' => now()->subMinutes(61)]);
        $this->assertSame(1, $this->runScheduler()['queued']);
        $this->assertSame(0, $this->runScheduler()['queued']);

        Mail::assertSent(TransactionalTemplatedMail::class, 1);
        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('ada@example.test')
            && $mail->subjectLine === 'Complete your purchase at Alpha Store'
            && str_contains($mail->htmlBody, 'Hi Ada,')
            && str_contains($mail->htmlBody, 'Widget')
            && str_contains($mail->htmlBody, 'https://alpha.example/cart/recover?token='));

        $log = AbandonedCartEmailLog::firstOrFail();
        $this->assertSame(AbandonedCartEmailLog::STATUS_SENT, $log->status);
        $hourId = AbandonedCartEmailTemplate::where('send_in_unit', 'hour')->value('id');
        $counts = array_column($this->body($this->controller()->index())['data']['templates'], 'emailsSent', 'id');
        $this->assertSame(1, $counts[$hourId]);

        // A day later the 1 day email follows.
        $dayAgo = now()->subHours(25)->startOfSecond();
        DB::table('carts')->update(['updated_at' => $dayAgo]);
        DB::table('abandoned_cart_email_logs')->update(['cart_activity_at' => $dayAgo]);
        $this->assertSame(1, $this->runScheduler()['queued']);
        Mail::assertSent(TransactionalTemplatedMail::class, 2);
    }

    public function test_stage_sent_by_the_previous_reminders_is_not_repeated(): void
    {
        // The previous job sent its 1hr email and set updated_at with it.
        $sentAt = now()->subMinutes(70)->startOfSecond();
        $this->cart(['user_id' => $this->userId], $sentAt);
        DB::table('carts')->update(['email_1hr_sent_at' => $sentAt]);
        $this->assertSame(0, $this->runScheduler()['queued']);

        // The next stage (1 day) still follows.
        $dayAgo = now()->subHours(25)->startOfSecond();
        DB::table('carts')->update(['updated_at' => $dayAgo, 'email_1hr_sent_at' => $dayAgo]);
        $this->assertSame(1, $this->runScheduler()['queued']);
        $this->assertSame(
            AbandonedCartEmailTemplate::where('send_in_unit', 'day')->where('send_in_value', 1)->value('id'),
            AbandonedCartEmailLog::firstOrFail()->template_id
        );
    }

    public function test_old_carts_and_disabled_switch_send_nothing(): void
    {
        $this->cart(['user_id' => $this->userId], now()->subDays(30));
        $this->assertSame(0, $this->runScheduler()['queued']);

        DB::table('carts')->update(['updated_at' => now()->subMinutes(90)]);
        $this->controller()->updateSettings($this->request('PUT', '/', ['enabled' => false]));
        $this->assertSame(0, $this->runScheduler()['queued']);

        Mail::assertNothingSent();
    }

    public function test_guest_with_checkout_email_gets_email_and_recovery_link_restores_cart(): void
    {
        $session = 'guest-abc';
        $this->cart(['session_id' => $session], now()->subMinutes(61));

        // No email yet: nothing to send.
        $this->assertSame(0, $this->runScheduler()['queued']);

        $saved = app(CheckoutFormDataController::class)->store($this->request('POST', '/api/web/checkout-form/save', [
            'billingFormData' => ['firstName' => 'Guest', 'email' => 'Guest@Example.test'],
        ], ['X-Session-ID' => '"' . $session . '"']));
        $this->assertSame(200, $saved->getStatusCode());
        $this->assertSame('guest@example.test', DB::table('abandoned_cart_guest_emails')->value('email'));

        // The template has a coupon: it is in the email and the link.
        $this->controller()->index();
        $template = AbandonedCartEmailTemplate::where('send_in_unit', 'hour')->firstOrFail();
        $template->update(['coupon_code_id' => $this->coupon('SAVE5')]);

        $this->assertSame(1, $this->runScheduler()['queued']);

        $token = null;
        Mail::assertSent(TransactionalTemplatedMail::class, function ($mail) use (&$token) {
            preg_match('#/cart/recover\?token=([A-Za-z0-9]+)&amp;couponCode=SAVE5#', $mail->htmlBody, $m);
            $token = $m[1] ?? null;

            return $mail->hasTo('guest@example.test') && str_contains($mail->htmlBody, 'SAVE5') && $token;
        });

        $data = $this->body(app(AbandonedCartRecoveryController::class)->recover(
            $this->request('GET', '/api/web/abandoned-cart/recover', ['token' => $token])
        ))['data'];
        $this->assertSame('guest', $data['shopperType']);
        $this->assertSame($session, $data['sessionId']);
        $this->assertSame('SAVE5', $data['couponCode']);
        $this->assertTrue($data['cartAvailable']);
        $this->assertSame('Widget', $data['items'][0]['name']);

        // Clicking the link stops the rest of this abandonment's emails.
        $dayAgo = now()->subHours(25)->startOfSecond();
        DB::table('carts')->update(['updated_at' => $dayAgo]);
        DB::table('abandoned_cart_email_logs')->update(['cart_activity_at' => $dayAgo, 'clicked_at' => now()]);
        $this->assertSame(0, $this->runScheduler()['queued']);

        $invalid = app(AbandonedCartRecoveryController::class)->recover(
            $this->request('GET', '/api/web/abandoned-cart/recover', ['token' => str_repeat('x', 48)])
        );
        $this->assertSame(404, $invalid->getStatusCode());
    }

    public function test_consent_and_placed_orders_are_respected(): void
    {
        DB::table('store_settings')->insert([
            'store_id' => self::STORE_ID,
            'miscellaneous' => json_encode(['requireMarketingConsent' => true]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->cart(['user_id' => $this->userId], now()->subMinutes(61));

        // The customer has not accepted abandoned cart emails.
        $this->assertSame(0, $this->runScheduler()['queued']);

        DB::table('customers')->update(['receive_review_emails' => 1]);
        DB::table('orders')->insert([
            'store_id' => self::STORE_ID, 'user_id' => $this->userId, 'is_draft' => 0, 'order_number' => '1001',
            'status' => 'Awaiting Fulfillment', 'total_amount' => 50, 'shipping_cost' => 0,
            'created_at' => now()->subMinutes(10), 'updated_at' => now()->subMinutes(10),
        ]);
        $this->assertSame(0, $this->runScheduler()['queued']);

        DB::table('orders')->delete();
        $this->assertSame(1, $this->runScheduler()['queued']);
    }
}
