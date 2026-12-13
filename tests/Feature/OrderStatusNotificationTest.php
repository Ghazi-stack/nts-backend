<?php

namespace Tests\Feature;

use App\Mail\NewOrderNotificationMail;
use App\Mail\OrderStatusUpdatedMail;
use App\Models\Order;
use App\Services\OrderStatusNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Settings > Order notifications, as in BigCommerce:
 * - checked statuses: the customer is emailed when the order moves to one;
 * - email message (on/off + address): the store is told about new orders.
 * A store that never saved its settings keeps its earlier behaviour.
 *
 * The tenant and central schemas are MySQL-only SQL, so the tables these
 * tests touch are rebuilt on SQLite and the real Order model, observer,
 * service and mailables are exercised.
 */
class OrderStatusNotificationTest extends TestCase
{
    private const STORE_ID = 4;
    private const OTHER_STORE_ID = 5;
    private const CUSTOMER_EMAIL = 'grace@example.test';
    private const STORE_EMAIL = 'orders@shop.example.test';
    private const ADMIN_EMAIL = 'platform-admin@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['tenant', 'central'] as $connection) {
            config(["database.connections.{$connection}" => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
            ]]);
            DB::purge($connection);
        }
        config(['mail.admin_notification_address' => null]);

        Schema::connection('central')->create('stores', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_store_id')->nullable();
            $table->string('name')->nullable();
            $table->string('base_url')->nullable();
            $table->timestamps();
        });
        DB::connection('central')->table('stores')->insert([
            ['legacy_store_id' => self::STORE_ID, 'name' => 'Test store', 'base_url' => 'shop.example.test'],
            ['legacy_store_id' => self::OTHER_STORE_ID, 'name' => 'Other store', 'base_url' => 'other.example.test'],
        ]);

        Schema::connection('tenant')->create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->unsignedBigInteger('billing_information_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('order_number')->nullable();
            $table->string('status')->nullable();
            $table->boolean('is_draft')->default(false);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->json('billing_address')->nullable();
            $table->decimal('total_amount', 10, 2)->nullable();
            $table->string('currency_symbol')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::connection('tenant')->create('billing_information', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('email')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('order_notification_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id')->unique();
            $table->string('email_address')->nullable();
            $table->boolean('email_enabled')->default(true);
            $table->json('notify_on_statuses')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('order_timelines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('store_id');
            $table->string('event_type');
            $table->string('title');
            $table->json('details')->nullable();
            $table->string('icon')->nullable();
            $table->timestamps();
        });
        Schema::connection('tenant')->create('shipments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('store_id');
            $table->timestamps();
        });
        Schema::connection('tenant')->create('logos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('store_id');
            $table->string('logo_url')->nullable();
            $table->timestamps();
        });

        Mail::fake();
    }

    // ----- Customer status emails: store with saved settings -------------

    public function test_a_checked_status_emails_the_customer(): void
    {
        $this->settings(['Shipped', 'Completed']);
        $order = $this->order();

        $order->update(['status' => 'Shipped']);

        Mail::assertSent(OrderStatusUpdatedMail::class, 1);
        Mail::assertSent(OrderStatusUpdatedMail::class, fn ($mail) => $mail->hasTo(self::CUSTOMER_EMAIL)
            && $mail->order->is($order) && $mail->newStatus === 'Shipped');
        $this->assertTrue(DB::connection('tenant')->table('order_timelines')
            ->where('order_id', $order->id)->where('title', 'Status update email sent')->exists());
    }

    public function test_an_unchecked_status_sends_nothing(): void
    {
        $this->settings(['Completed']);

        $this->order()->update(['status' => 'Shipped']);

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_a_status_outside_the_legacy_list_is_sent_when_checked(): void
    {
        $this->settings(['Cancelled']);

        $this->order()->update(['status' => 'Cancelled']);

        Mail::assertSent(OrderStatusUpdatedMail::class, fn ($mail) => $mail->newStatus === 'Cancelled');
    }

    public function test_no_checked_status_sends_nothing(): void
    {
        $this->settings([]);

        $this->order()->update(['status' => 'Shipped']);

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_the_email_message_switch_does_not_stop_customer_emails(): void
    {
        $this->settings(['Shipped'], ['email_enabled' => false]);

        $this->order()->update(['status' => 'Shipped']);

        Mail::assertSent(OrderStatusUpdatedMail::class, 1);
    }

    public function test_another_stores_settings_are_never_used(): void
    {
        $this->settings(['Shipped']);

        $this->order(['store_id' => self::OTHER_STORE_ID])->update(['status' => 'Shipped']);

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_saving_without_a_status_change_sends_nothing(): void
    {
        $this->settings(['Awaiting Fulfillment']);

        $this->order()->update(['email' => 'changed@example.test']);

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_draft_orders_send_nothing(): void
    {
        $this->settings(['Shipped']);

        $this->order(['is_draft' => true, 'order_number' => null])->update(['status' => 'Shipped']);

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_placing_a_draft_sends_no_status_email(): void
    {
        $this->settings(['Awaiting Fulfillment']);
        $order = $this->order(['is_draft' => true, 'status' => 'Incomplete']);

        $order->update(['is_draft' => false, 'status' => 'Awaiting Fulfillment']);

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_a_rolled_back_status_change_sends_nothing(): void
    {
        $this->settings(['Shipped']);
        $order = $this->order();

        DB::connection('tenant')->beginTransaction();
        $order->update(['status' => 'Shipped']);
        Mail::assertNotSent(OrderStatusUpdatedMail::class);
        DB::connection('tenant')->rollBack();

        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_a_committed_status_change_is_sent_once_after_commit(): void
    {
        $this->settings(['Shipped']);
        $order = $this->order();

        DB::connection('tenant')->transaction(function () use ($order) {
            $order->update(['status' => 'Shipped']);
            // A second save in the same transaction must not hide the change.
            $order->update(['email' => 'changed@example.test']);
            Mail::assertNotSent(OrderStatusUpdatedMail::class);
        });

        Mail::assertSent(OrderStatusUpdatedMail::class, 1);
    }

    public function test_the_admin_copy_is_still_sent_with_the_customer_email(): void
    {
        config(['mail.admin_notification_address' => self::ADMIN_EMAIL]);
        $this->settings(['Shipped']);

        $this->order()->update(['status' => 'Shipped']);

        Mail::assertSent(OrderStatusUpdatedMail::class, 2);
        Mail::assertSent(OrderStatusUpdatedMail::class, fn ($mail) => $mail->hasTo(self::ADMIN_EMAIL));
    }

    public function test_a_mail_failure_does_not_fail_the_status_change(): void
    {
        // No central store for this legacy id: the mailable cannot be built.
        $order = $this->order(['store_id' => 99]);
        DB::connection('tenant')->table('order_notification_settings')->insert([
            'store_id' => 99, 'email_address' => self::STORE_EMAIL, 'email_enabled' => true,
            'notify_on_statuses' => json_encode(['Shipped']),
        ]);

        $order->update(['status' => 'Shipped']);

        $this->assertSame('Shipped', DB::connection('tenant')->table('orders')->where('id', $order->id)->value('status'));
        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    // ----- Store without saved settings: behaviour unchanged --------------

    public function test_without_settings_other_paths_still_send_nothing(): void
    {
        // Cancel, refund, Stripe webhooks, tracking import: no email before, none now.
        $this->order()->update(['status' => 'Shipped']);

        Mail::assertNothingSent();
    }

    public function test_without_settings_the_status_update_uses_the_legacy_list(): void
    {
        $notifier = app(OrderStatusNotificationService::class);
        $order = $this->order();

        $this->assertTrue($notifier->sendCustomerStatusEmail($order, 'Awaiting Fulfillment', 'Shipped', true));
        $this->assertFalse($notifier->sendCustomerStatusEmail($order, 'Shipped', 'Cancelled', true));
        // As before: saving the same status again sends it again.
        $this->assertTrue($notifier->sendCustomerStatusEmail($order, 'Shipped', 'Shipped', true));

        Mail::assertSent(OrderStatusUpdatedMail::class, 2);
    }

    // ----- New order notification to the store ----------------------------

    public function test_a_new_order_emails_the_store_when_switched_on(): void
    {
        $this->settings([]);
        $order = $this->order();

        $this->assertTrue(app(OrderStatusNotificationService::class)->sendNewOrderNotification($order));

        Mail::assertSent(NewOrderNotificationMail::class, fn ($mail) => $mail->hasTo(self::STORE_EMAIL) && $mail->order->is($order));
        Mail::assertNotSent(OrderStatusUpdatedMail::class);
    }

    public function test_the_new_order_email_renders_the_order(): void
    {
        $html = (new NewOrderNotificationMail($this->order()))->render();

        $this->assertStringContainsString('New order #1001', $html);
        $this->assertStringContainsString('Grace Hopper', $html);
        $this->assertStringContainsString(self::CUSTOMER_EMAIL, $html);
        $this->assertStringContainsString('https://shop.example.test', $html);
    }

    public function test_no_new_order_email_when_switched_off_or_not_set_up(): void
    {
        $notifier = app(OrderStatusNotificationService::class);

        $this->assertFalse($notifier->sendNewOrderNotification($this->order()));

        $this->settings([], ['email_enabled' => false]);
        $this->assertFalse($notifier->sendNewOrderNotification($this->order()));
        $this->assertFalse($notifier->sendNewOrderNotification($this->order(['is_draft' => true, 'order_number' => null])));

        Mail::assertNothingSent();
    }

    public function test_a_new_order_emails_every_address_in_the_list(): void
    {
        $this->settings([], ['email_address' => 'orders@shop.example.test,owner@shop.example.test']);

        $this->assertTrue(app(OrderStatusNotificationService::class)->sendNewOrderNotification($this->order()));

        Mail::assertSent(NewOrderNotificationMail::class, fn ($mail) => $mail->hasTo('orders@shop.example.test') && $mail->hasTo('owner@shop.example.test'));
    }

    public function test_the_email_list_keeps_valid_unique_addresses(): void
    {
        $this->assertSame(
            ['a@example.test', 'b@example.test'],
            OrderStatusNotificationService::emailList(' a@example.test, ,not-an-email, b@example.test, A@example.test')
        );
        $this->assertSame([], OrderStatusNotificationService::emailList(null));
    }

    // ----- Saving the settings (Settings > Order notifications) ----------

    public function test_settings_save_with_the_email_message_off_and_no_address(): void
    {
        $this->settings([], ['email_address' => 'kept@shop.example.test']);

        $response = $this->saveSettings(['emailAddress' => '', 'emailEnabled' => false, 'notifyOnStatuses' => ['Shipped']]);

        $this->assertSame(200, $response->getStatusCode());
        $row = DB::connection('tenant')->table('order_notification_settings')->where('store_id', self::STORE_ID)->first();
        $this->assertSame(0, (int) $row->email_enabled);
        $this->assertSame('kept@shop.example.test', $row->email_address); // kept for when it is turned on again
        $this->assertSame(['Shipped'], json_decode($row->notify_on_statuses, true));
    }

    public function test_settings_accept_a_comma_separated_list_and_reject_a_bad_address(): void
    {
        $response = $this->saveSettings(['emailAddress' => ' orders@shop.example.test , owner@shop.example.test', 'emailEnabled' => true]);
        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(
            'orders@shop.example.test,owner@shop.example.test',
            DB::connection('tenant')->table('order_notification_settings')->where('store_id', self::STORE_ID)->value('email_address')
        );

        $this->assertSame(422, $this->saveSettings(['emailAddress' => 'orders@shop.example.test, nope', 'emailEnabled' => true])->getStatusCode());
        $this->assertSame(422, $this->saveSettings(['emailAddress' => '', 'emailEnabled' => true])->getStatusCode());
        // Old clients that never send emailEnabled still need an address
        $this->assertSame(422, $this->saveSettings(['emailAddress' => ''])->getStatusCode());
    }

    private function saveSettings(array $input)
    {
        $request = \Illuminate\Http\Request::create('/api/dashboard/order-notifications/settings', 'POST', $input);
        $request->attributes->set('resolved_store', (object) ['legacy_store_id' => self::STORE_ID]);
        $this->app->instance('request', $request);

        return app(\App\Http\Controllers\api\Admin\OrderNotificationController::class)->saveSettings($request);
    }

    // ---------------------------------------------------------------

    private function settings(array $statuses, array $overrides = []): void
    {
        DB::connection('tenant')->table('order_notification_settings')->insert(array_replace([
            'store_id' => self::STORE_ID, 'email_address' => self::STORE_EMAIL, 'email_enabled' => true,
            'notify_on_statuses' => json_encode($statuses), 'created_at' => now(), 'updated_at' => now(),
        ], $overrides));
    }

    private function order(array $overrides = []): Order
    {
        $storeId = $overrides['store_id'] ?? self::STORE_ID;
        $billingId = DB::connection('tenant')->table('billing_information')->insertGetId([
            'store_id' => $storeId, 'first_name' => 'Grace', 'last_name' => 'Hopper', 'email' => self::CUSTOMER_EMAIL,
        ]);

        $id = DB::connection('tenant')->table('orders')->insertGetId(array_replace([
            'store_id' => $storeId, 'billing_information_id' => $billingId, 'order_number' => '1001',
            'status' => 'Awaiting Fulfillment', 'is_draft' => false, 'name' => 'Grace Hopper', 'email' => self::CUSTOMER_EMAIL,
            'billing_address' => json_encode(['firstName' => 'Grace', 'lastName' => 'Hopper', 'email' => self::CUSTOMER_EMAIL]),
            'total_amount' => 25, 'currency_symbol' => '$', 'created_at' => now(), 'updated_at' => now(),
        ], $overrides));

        return Order::findOrFail($id);
    }
}
