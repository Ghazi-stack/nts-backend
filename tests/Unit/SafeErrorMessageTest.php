<?php

namespace Tests\Unit;

use App\Support\SafeErrorMessage;
use Illuminate\Database\QueryException;
use Tests\TestCase;

class SafeErrorMessageTest extends TestCase
{
    public function test_database_error_is_replaced_by_a_generic_message(): void
    {
        $e = new QueryException('tenant', 'select * from `billing` where email = ?', ['a@b.com'], new \PDOException("Table 'billing' doesn't exist"));

        $this->assertTrue(SafeErrorMessage::isInternal($e));
        $this->assertSame(SafeErrorMessage::GENERIC, SafeErrorMessage::for($e));
    }

    public function test_shipping_or_coupon_message_is_kept(): void
    {
        $e = new \RuntimeException('The selected shipping method is not available for this destination.');

        $this->assertFalse(SafeErrorMessage::isInternal($e));
        $this->assertSame('The selected shipping method is not available for this destination.', SafeErrorMessage::for($e));
    }
}
