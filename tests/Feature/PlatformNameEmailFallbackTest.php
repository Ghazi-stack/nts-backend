<?php

namespace Tests\Feature;

use App\Mail\StoreOwnershipTransferOtpMail;
use Tests\TestCase;

/**
 * When an email's store name (or logo) is not found, every email shows the
 * platform name (config app.platform_name, "XLCommerce"), as BigCommerce
 * emails say "BigCommerce": never "Our Store", "Store", APP_NAME
 * ("Laravel") or MAIL_FROM_NAME.
 */
class PlatformNameEmailFallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name'          => 'Laravel',
            'mail.from.address' => 'no-reply@example.com',
            'mail.from.name'    => 'Server Blink',
        ]);
    }

    public function test_platform_name_defaults_to_xlcommerce_and_follows_the_config(): void
    {
        $this->assertSame('XLCommerce', platform_name());

        config(['app.platform_name' => 'My Platform']);
        $this->assertSame('My Platform', platform_name());

        // Empty: still XLCommerce, never blank.
        config(['app.platform_name' => '  ']);
        $this->assertSame('XLCommerce', platform_name());
    }

    public function test_an_email_without_a_store_is_sent_and_branded_as_the_platform(): void
    {
        $mail = new StoreOwnershipTransferOtpMail('123456', 'owner@example.com', 'admin@example.com', null);
        $mail->build();

        $this->assertSame([['name' => 'XLCommerce', 'address' => 'no-reply@example.com']], $mail->from);

        $html = $mail->render();
        $this->assertStringContainsString('<span>XLCommerce</span>', $html);
        $this->assertStringContainsString('<strong>XLCommerce</strong>', $html);
        $this->assertStringNotContainsString('Our Store', $html);
        $this->assertStringNotContainsString('Server Blink', $html);
    }

    public function test_every_email_template_compiles(): void
    {
        foreach (glob(resource_path('views/emails/*.blade.php')) as $file) {
            $compiled = \Illuminate\Support\Facades\Blade::compileString(file_get_contents($file));

            try {
                token_get_all($compiled, TOKEN_PARSE);
            } catch (\ParseError $e) {
                $this->fail(basename($file) . ': ' . $e->getMessage());
            }
        }

        $this->addToAssertionCount(1);
    }

    public function test_no_email_template_or_mail_class_falls_back_to_a_generic_store_name(): void
    {
        $files = array_merge(
            glob(resource_path('views/emails/*.blade.php')),
            glob(app_path('Mail/*.php'))
        );

        foreach ($files as $file) {
            $source = file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression("/'Our Store'/", $source, basename($file));
            $this->assertDoesNotMatchRegularExpression("/->name\s*(\?\?|\?:)\s*'Store'/", $source, basename($file));
            $this->assertStringNotContainsString("config('app.name')", $source, basename($file));
        }
    }
}
