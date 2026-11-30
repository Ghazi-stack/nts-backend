<?php

namespace Tests\Unit;

use App\Http\Resources\TransactionalEmailTemplateResource;
use App\Models\TransactionalEmailTemplate;
use App\Services\TransactionalEmailService;
use Illuminate\Http\Request;
use Tests\TestCase;

class TransactionalEmailAlwaysEnabledTest extends TestCase
{
    public function test_password_reset_and_sign_in_link_cannot_be_disabled(): void
    {
        $this->assertFalse(TransactionalEmailService::canDisable('password_reset'));
        $this->assertFalse(TransactionalEmailService::canDisable('sign_in_link_request'));
        $this->assertTrue(TransactionalEmailService::canDisable('order_email'));
    }

    public function test_always_enabled_templates_send_without_a_database_lookup(): void
    {
        $svc = new TransactionalEmailService();

        // Returns before querying the tenant DB, so no connection is needed.
        $this->assertTrue($svc->isEnabled(4, 'password_reset'));
        $this->assertTrue($svc->isEnabled(4, 'sign_in_link_request'));
    }

    public function test_resource_reports_enabled_and_can_disable(): void
    {
        $locked = (new TransactionalEmailTemplateResource(
            new TransactionalEmailTemplate(['key' => 'password_reset', 'enabled' => false])
        ))->toArray(Request::create('/'));

        $this->assertTrue($locked['enabled']);
        $this->assertFalse($locked['canDisable']);

        $normal = (new TransactionalEmailTemplateResource(
            new TransactionalEmailTemplate(['key' => 'order_email', 'enabled' => false])
        ))->toArray(Request::create('/'));

        $this->assertFalse((bool) $normal['enabled']);
        $this->assertTrue($normal['canDisable']);
    }
}
