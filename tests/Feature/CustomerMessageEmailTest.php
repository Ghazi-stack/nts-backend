<?php

namespace Tests\Feature;

use App\Http\Controllers\api\Admin\StaffLogController;
use App\Http\Controllers\api\Web\CustomerMessageController;
use App\Mail\CustomerMessageAdminMail;
use App\Mail\CustomerMessageReplyMail;
use App\Mail\TransactionalTemplatedMail;
use App\Models\Store;
use App\Services\StoreIdentity;
use App\Services\TransactionalEmailService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Order messages (Dashboard > Orders > Messages and the storefront):
 * - store reply → customer email: the "Order Notification" template when
 *   it is on, else the store's Blade email;
 * - customer message → store admin email;
 * - the reply is in the staff log with the message and order number.
 *
 * sqlite in-memory tenant database; the controller is called directly.
 */
class CustomerMessageEmailTest extends TestCase
{
    private const STORE_ID = 10;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'database.connections.tenant'  => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'mail.admin_notification_address' => 'platform@example.com',
        ]);
        DB::purge('central');
        DB::purge('tenant');

        Schema::connection('central')->create('stores', function (Blueprint $t) {
            $t->id();
            $t->string('name')->nullable();
            $t->string('base_url')->nullable();
            $t->unsignedBigInteger('legacy_store_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
        });
        DB::connection('central')->table('stores')->insert([
            'id' => 1, 'name' => 'Newtown Space', 'base_url' => 'https://newtown.test', 'legacy_store_id' => self::STORE_ID,
        ]);

        $tenant = Schema::connection('tenant');
        $tenant->create('customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->timestamps();
        });
        $tenant->create('orders', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('order_number')->nullable();
            $t->boolean('is_draft')->default(false);
            $t->text('billing_address')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        $tenant->create('customer_messages', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->unsignedBigInteger('customer_id')->nullable();
            $t->unsignedBigInteger('order_id')->nullable();
            $t->string('order_number')->nullable();
            $t->string('sender_type');
            $t->unsignedBigInteger('parent_id')->nullable();
            $t->string('subject')->nullable();
            $t->text('message')->nullable();
            $t->boolean('is_read')->default(false);
            $t->boolean('is_flagged')->default(false);
            $t->timestamps();
        });
        $tenant->create('staff_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id')->nullable();
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('username')->nullable();
            $t->string('action');
            $t->string('ip_address')->nullable();
            $t->string('action_type')->nullable();
            $t->string('model_type')->nullable();
            $t->unsignedBigInteger('model_id')->nullable();
            $t->text('old_values')->nullable();
            $t->text('new_values')->nullable();
            $t->timestamps();
        });
        $tenant->create('order_notification_settings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('email_address')->nullable();
            $t->timestamps();
        });
        $tenant->create('logos', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('store_id');
            $t->string('logo_url')->nullable();
            $t->timestamps();
        });

        DB::connection('tenant')->table('customers')->insert([
            'id' => 1, 'store_id' => self::STORE_ID, 'first_name' => 'Ali', 'last_name' => 'Khan', 'email' => 'ali@example.com',
        ]);
        DB::connection('tenant')->table('orders')->insert([
            ['id' => 5, 'store_id' => self::STORE_ID, 'customer_id' => 1, 'order_number' => 100, 'is_draft' => false,
             'billing_address' => json_encode(['email' => 'billing@example.com', 'firstName' => 'Ali'])],
            ['id' => 6, 'store_id' => self::STORE_ID, 'customer_id' => null, 'order_number' => 101, 'is_draft' => false,
             'billing_address' => json_encode(['email' => 'guest@example.com', 'firstName' => 'Sara'])],
        ]);

        // Store context of the request (legacy store ID 10).
        request()->attributes->set('resolved_store', (object) ['id' => 1, 'legacy_store_id' => self::STORE_ID]);

        $store = new Store();
        $store->forceFill(['id' => 1, 'name' => 'Newtown Space', 'legacy_store_id' => self::STORE_ID, 'user_id' => 999]);
        $identity = Mockery::mock(StoreIdentity::class);
        $identity->shouldReceive('storeModelForStoreId')->andReturn($store);
        $identity->shouldReceive('storeForStoreId')->andReturn((object) ['name' => 'Newtown Space']);
        $this->app->instance(StoreIdentity::class, $identity);

        Mail::fake();
    }

    private const TEMPLATED = ['subject' => 'New Reply to your Order Message', 'html' => '<p>Hi</p>', 'text' => 'Hi', 'headers' => []];

    /**
     * "Order Notification" on/off; $rendered is the store's template,
     * $default the built-in default template (used when the store's is not usable).
     */
    private function emailService(bool $enabled, ?array $rendered = null, ?array $default = null): void
    {
        $service = Mockery::mock(TransactionalEmailService::class);
        $service->shouldReceive('isEnabled')->with(self::STORE_ID, 'order_notification')->andReturn($enabled);
        $service->shouldReceive('renderForMail')->andReturnUsing(function ($storeId, $key, $context) use ($rendered) {
            $this->lastContext = $context();
            return $rendered;
        });
        $service->shouldReceive('renderDefaultForMail')->andReturn($default);
        $this->app->instance(TransactionalEmailService::class, $service);
    }

    private ?array $lastContext = null;

    private function reply(string $orderNumber = '100'): array
    {
        $request = Request::create('/', 'POST', ['order_id' => $orderNumber, 'subject' => 'Your order', 'message' => "Line one\nLine two"]);
        $response = app(CustomerMessageController::class)->adminReply($request);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());

        return $response->getData(true);
    }

    public function test_reply_uses_the_order_notification_template_when_it_is_on(): void
    {
        $this->emailService(true, self::TEMPLATED);

        $this->reply();

        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('ali@example.com'));
        $this->assertSame('Ali', $this->lastContext['customer']['first_name']);
        $this->assertSame("Line one\nLine two", $this->lastContext['message_data']['body']);
    }

    public function test_reply_sends_no_email_to_the_customer_when_order_notification_is_off(): void
    {
        $this->emailService(false);

        $this->reply();

        Mail::assertNothingSent();
    }

    public function test_reply_uses_the_default_template_when_the_store_template_is_not_usable(): void
    {
        $this->emailService(true, null, self::TEMPLATED);

        $this->reply();

        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('ali@example.com'));
    }

    public function test_guest_order_reply_goes_to_the_billing_email(): void
    {
        $this->emailService(true, self::TEMPLATED);

        $this->reply('101');

        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('guest@example.com'));
        $this->assertSame('Sara', $this->lastContext['customer']['first_name']);
    }

    public function test_reply_is_in_the_staff_log_with_message_and_order_number(): void
    {
        $this->emailService(false);

        $data = $this->reply();

        $log = DB::connection('tenant')->table('staff_logs')->first();
        $this->assertNotNull($log);
        $this->assertSame('CustomerMessage', $log->model_type);
        $this->assertSame($data['data']['id'], (int) $log->model_id);

        $list = app(StaffLogController::class)->index(Request::create('/', 'GET'))->getData(true);
        $this->assertSame('CustomerMessage', $list['data'][0]['modelType']);
        $this->assertSame('100', $list['data'][0]['orderNumber']);
    }

    public function test_customer_message_reaches_the_admin_through_order_notification_when_it_is_on(): void
    {
        DB::connection('tenant')->table('order_notification_settings')->insert([
            'store_id' => self::STORE_ID, 'email_address' => 'orders@newtown.test',
        ]);
        $this->emailService(true, self::TEMPLATED);

        $this->sendAsCustomer();

        Mail::assertSent(TransactionalTemplatedMail::class, fn ($mail) => $mail->hasTo('orders@newtown.test')
            && ($mail->headerBag['reply_to'] ?? null) === 'ali@example.com');
        Mail::assertNotSent(CustomerMessageAdminMail::class);
        // "<customer> has sent you a message about your order."
        $this->assertSame('Ali Khan', $this->lastContext['store']['__toString']);
        $this->assertSame('Question', $this->lastContext['message_data']['subject']);
    }

    public function test_customer_message_reaches_the_admin_as_the_default_email_when_order_notification_is_off(): void
    {
        DB::connection('tenant')->table('order_notification_settings')->insert([
            'store_id' => self::STORE_ID, 'email_address' => 'orders@newtown.test',
        ]);
        $this->emailService(false);

        $this->sendAsCustomer();

        Mail::assertNotSent(TransactionalTemplatedMail::class);
        Mail::assertSent(CustomerMessageAdminMail::class, function ($mail) {
            $html = $mail->render();

            return $mail->hasTo('orders@newtown.test')
                && str_contains($html, 'Line one')
                && str_contains($html, '#100');
        });
    }

    public function test_customer_message_falls_back_to_the_platform_address(): void
    {
        $this->emailService(false);

        $this->sendAsCustomer();

        Mail::assertSent(CustomerMessageAdminMail::class, fn ($mail) => $mail->hasTo('platform@example.com'));
    }

    public function test_an_empty_edit_does_not_blank_the_message(): void
    {
        $id = DB::connection('tenant')->table('customer_messages')->insertGetId([
            'store_id' => self::STORE_ID, 'order_id' => 5, 'order_number' => '100',
            'sender_type' => 'admin', 'subject' => 'Keep me', 'message' => 'Body',
        ]);

        $response = app(CustomerMessageController::class)->updateMessage(
            Request::create('/', 'PUT', ['subject' => '', 'message' => '   ', 'is_read' => true]),
            $id
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getContent());
        $row = DB::connection('tenant')->table('customer_messages')->find($id);
        $this->assertSame('Keep me', $row->subject);
        $this->assertSame('Body', $row->message);
    }

    private function sendAsCustomer(): void
    {
        $user = new \App\Models\User();
        $user->forceFill(['id' => 50, 'name' => 'Ali Khan', 'email' => 'ali@example.com', 'userRole' => 2]);
        $user->setRelation('customer', \App\Models\Customer::on('tenant')->find(1));
        $this->actingAs($user, 'sanctum');

        $request = Request::create('/', 'POST', ['order_id' => '100', 'subject' => 'Question', 'message' => "Line one\nLine two"]);
        $response = app(CustomerMessageController::class)->store($request);
        $this->assertSame(201, $response->getStatusCode(), $response->getContent());
    }
}
