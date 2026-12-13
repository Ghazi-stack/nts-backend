<?php

namespace App\Services\AbandonedCart;

/**
 * The built-in abandoned cart saver email: the three default timings
 * (BigCommerce's 1 hour, 1 day, 2 days), the default phrases and the HTML.
 *
 * The HTML uses EmailTemplateEngine syntax: {{lang 'phrase'}} for phrases,
 * {{store.name}}, {{customer.firstName}}, {{#each cart.items}} ... and
 * {{recoveryUrl}}. AbandonedCartEmailContext::variables() lists every value.
 */
final class AbandonedCartDefaultTemplate
{
    /** Default templates created for a store: [value, unit]. */
    public const DEFAULT_TIMINGS = [
        [1, 'hour'],
        [1, 'day'],
        [2, 'day'],
    ];

    public const SUBJECT = "{{lang 'subject'}}";

    /** @return array<string, string> phrase name => phrase value */
    public static function phrases(): array
    {
        return [
            'subject'       => 'Complete your purchase at {{store.name}}',
            'title'         => 'Complete your purchase',
            'hello'         => 'Hi {{customer.firstName}},',
            'message'       => "You recently visited our online store and we noticed that you didn't complete your order for the following items:",
            'quantity'      => 'Qty:',
            'subtotal'      => 'Subtotal:',
            'couponMessage' => 'Use coupon code <strong>{{coupon.code}}</strong> to save on your order. It is applied automatically when you complete your order.',
            'completeOrder' => 'Complete Your Order',
            'closing'       => 'If you have any questions, simply reply to this email. We are happy to help.',
            'thanks'        => 'Thank you,<br>{{store.name}}',
        ];
    }

    public static function html(): string
    {
        $cell = 'padding:14px 0;border-bottom:1px solid #e5e5e5;vertical-align:top;';
        $font = "font-family:Montserrat,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,'Helvetica Neue',Arial,sans-serif;";

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<meta name="viewport" content="width=device-width">
<title>{{lang 'title'}}</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f4;{$font}color:#333">
<table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f4;padding:24px 0">
<tr><td align="center">
<table width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:6px;overflow:hidden">
<tr><td align="center" style="padding:28px 32px 12px">
{{#if store.logoUrl}}<a href="{{store.url}}"><img src="{{store.logoUrl}}" alt="{{store.name}}" style="max-height:64px;max-width:240px;border:0"></a>{{else}}<a href="{{store.url}}" style="font-size:22px;font-weight:600;color:#333;text-decoration:none">{{store.name}}</a>{{/if}}
</td></tr>
<tr><td style="padding:12px 32px 0">
<h1 style="margin:0 0 16px;font-size:22px;font-weight:600;color:#333">{{lang 'title'}}</h1>
<p style="margin:0 0 12px;font-size:14px;line-height:1.6">{{lang 'hello'}}</p>
<p style="margin:0 0 8px;font-size:14px;line-height:1.6">{{lang 'message'}}</p>
<table width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;border-top:1px solid #e5e5e5;margin:12px 0 8px">
{{#each cart.items}}<tr>
<td width="76" style="{$cell}">{{#if this.imageUrl}}<img src="{{this.imageUrl}}" alt="{{this.name}}" width="60" height="60" style="display:block;width:60px;height:60px;object-fit:cover;border:1px solid #ddd;border-radius:4px">{{else}}<div style="width:60px;height:60px;background:#f5f5f5;border:1px solid #ddd;border-radius:4px"></div>{{/if}}</td>
<td style="{$cell}font-size:13px;color:#666"><p style="margin:0 0 4px;font-size:14px;font-weight:600;color:#333">{{this.name}}</p>{{#if this.sku}}<p style="margin:0;font-size:12px;color:#666">{{this.sku}}</p>{{/if}}{{#if this.price}}<p style="margin:4px 0 0;font-size:12px;color:#666">{{this.price}}</p>{{/if}}</td>
<td width="70" style="{$cell}font-size:13px;color:#555;white-space:nowrap">{{lang 'quantity'}} {{this.quantity}}</td>
<td width="80" align="right" style="{$cell}font-size:14px;font-weight:600;color:#333;white-space:nowrap">{{this.total}}</td>
</tr>{{/each}}
</table>
{{#if cart.subtotal}}<p style="margin:0 0 16px;font-size:14px;text-align:right"><strong>{{lang 'subtotal'}} {{cart.subtotal}}</strong></p>{{/if}}
{{#if coupon.code}}<p style="margin:0 0 16px;padding:12px 16px;background:#f0f7ff;border:1px dashed #3c64f4;border-radius:4px;font-size:14px;line-height:1.6">{{lang 'couponMessage'}}</p>{{/if}}
<p style="margin:24px 0;text-align:center"><a href="{{recoveryUrl}}" style="display:inline-block;padding:12px 28px;background:#3c64f4;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none;border-radius:4px">{{lang 'completeOrder'}}</a></p>
<p style="margin:0 0 12px;font-size:14px;line-height:1.6">{{lang 'closing'}}</p>
<p style="margin:0 0 28px;font-size:14px;line-height:1.6">{{lang 'thanks'}}</p>
</td></tr>
<tr><td align="center" style="padding:16px 32px;border-top:1px solid #e5e5e5;font-size:12px;color:#999">
&copy; {{year}} <a href="{{store.url}}" style="color:#999">{{store.name}}</a>
</td></tr>
</table>
</td></tr>
</table>
</body>
</html>
HTML;
    }
}
