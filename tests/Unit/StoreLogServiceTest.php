<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Services\StoreLogService;
use PHPUnit\Framework\TestCase;

class StoreLogServiceTest extends TestCase
{
    public function test_order_number_uses_dynamic_sequence_not_internal_id(): void
    {
        $order = new Order();
        $order->id = 57;
        $order->order_number = '100245';

        $this->assertSame('100245', StoreLogService::orderNumber($order));
    }

    public function test_order_number_falls_back_to_id_when_not_assigned(): void
    {
        $order = new Order();
        $order->id = 57;
        $order->order_number = '';

        $this->assertSame('57', StoreLogService::orderNumber($order));

        $order->order_number = null;
        $this->assertSame('57', StoreLogService::orderNumber($order));
    }

    public function test_order_number_handles_missing_order(): void
    {
        $this->assertSame('', StoreLogService::orderNumber(null));
    }

    public function test_diff_returns_only_changed_fields(): void
    {
        $old = ['status' => 'Pending', 'total_amount' => '10.00', 'comments' => null, 'updated_at' => '2026-01-01'];
        $new = ['status' => 'Shipped', 'total_amount' => 10.0 + 0, 'comments' => null, 'updated_at' => '2026-02-02'];

        $changes = StoreLogService::diff($old, $new);

        $this->assertSame(['status'], array_keys(array_diff_key($changes, ['total_amount' => 1])));
        $this->assertSame(['old' => 'Pending', 'new' => 'Shipped'], $changes['status']);
        $this->assertArrayNotHasKey('comments', $changes);
        $this->assertArrayNotHasKey('updated_at', $changes);
    }

    public function test_diff_treats_bool_and_int_flags_as_equal(): void
    {
        $this->assertSame([], StoreLogService::diff(['is_draft' => 1], ['is_draft' => true]));
        $this->assertSame([], StoreLogService::diff(['newsletter' => 0], ['newsletter' => false]));
    }

    public function test_stripe_error_data_extracts_decline_details(): void
    {
        $e = \Stripe\Exception\CardException::factory(
            'Your card was declined.',
            402,
            null,
            ['error' => [
                'message'        => 'Your card was declined.',
                'code'           => 'card_declined',
                'decline_code'   => 'insufficient_funds',
                'payment_intent' => ['id' => 'pi_123', 'object' => 'payment_intent'],
            ]],
            null,
            'card_declined',
            'insufficient_funds'
        );

        $this->assertSame([
            'error_code'     => 'card_declined',
            'decline_code'   => 'insufficient_funds',
            'transaction_id' => 'pi_123',
        ], StoreLogService::stripeErrorData($e));

        $this->assertSame([], StoreLogService::stripeErrorData(new \RuntimeException('x')));
    }

    public function test_diff_respects_custom_ignore_list(): void
    {
        $changes = StoreLogService::diff(['password' => 'a', 'email' => 'x@y.z'], ['password' => 'b', 'email' => 'x@y.z'], ['password']);

        $this->assertSame([], $changes);
    }
}
