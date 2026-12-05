<?php

namespace Tests\Unit;

use App\Services\GuestCheckoutCustomerResolver;
use PHPUnit\Framework\TestCase;

class GuestCheckoutCustomerResolverTest extends TestCase
{
    public function test_email_normalization_trims_and_compares_case_insensitively(): void
    {
        $this->assertSame('ada@example.test', GuestCheckoutCustomerResolver::normalizeEmail('  ADA@Example.Test  '));
        $this->assertSame('ada@example.test', GuestCheckoutCustomerResolver::normalizeEmail('ada@example.test'));
        $this->assertSame('', GuestCheckoutCustomerResolver::normalizeEmail(" \t "));
    }
}
