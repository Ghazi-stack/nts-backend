<?php

namespace App\Services\GiftCertificates;

use App\Models\GiftCertificate;
use App\Models\GiftCertificateTemplate;
use App\Services\CurrencyPrecision;
use App\Services\TransactionalEmailService;
use App\Support\StoreFormat;

/**
 * The gift certificate designs of BigCommerce (Storefront > Gift certificate
 * templates). A store can edit, preview and restore them, not add or delete.
 * Only edited designs are stored; the others are the built-in ones below.
 */
class GiftCertificateTemplates
{
    /** key => [name, headline, colour] */
    private const DESIGNS = [
        'birthday'    => ['Birthday', 'Happy Birthday!', '#c2417c'],
        'boy'         => ['Boy', 'It\'s a Boy!', '#2f6fb3'],
        'celebration' => ['Celebration', 'Congratulations!', '#7a4bb5'],
        'christmas'   => ['Christmas', 'Merry Christmas!', '#b3261e'],
        'general'     => ['General', 'A Gift for You', '#34495e'],
        'girl'        => ['Girl', 'It\'s a Girl!', '#d2689a'],
    ];

    /** Placeholders a design may use (the names BigCommerce uses). */
    public const VARIABLES = [
        '%%GLOBAL_HeaderLogo%%'                => 'Store logo, or the store name',
        '%%GLOBAL_GiftCertificateTo%%'         => 'Recipient name',
        '%%GLOBAL_GiftCertificateFrom%%'       => 'Sender name',
        '%%GLOBAL_GiftCertificateMessage%%'    => 'Message from the sender',
        '%%GLOBAL_GiftCertificateAmount%%'     => 'Certificate amount',
        '%%GLOBAL_GiftCertificateCode%%'       => 'Certificate code',
        '%%GLOBAL_GiftCertificateExpiryInfo%%' => 'Expiry text (empty without an expiry date)',
        '%%LNG_GiftCertificate%%'              => 'The words "Gift Certificate"',
        '%%LNG_GiftCertificateCode%%'          => 'Label of the code',
        '%%LNG_GiftCertificateTo%%'            => 'Label "To"',
        '%%LNG_GiftCertificateFrom%%'          => 'Label "From"',
        '%%LNG_RedeemGiftCertificate%%'        => 'How to redeem the certificate',
    ];

    /** @return string[] */
    public static function keys(): array
    {
        return array_keys(self::DESIGNS);
    }

    /** @return array<int, array{key: string, name: string, isEdited: bool}> */
    public function list(int $storeId): array
    {
        $edited = GiftCertificateTemplate::query()->where('store_id', $storeId)->pluck('template')->all();

        return array_map(fn (string $key) => [
            'key' => $key, 'name' => self::DESIGNS[$key][0], 'isEdited' => in_array($key, $edited, true),
        ], self::keys());
    }

    public function html(int $storeId, string $key): string
    {
        return GiftCertificateTemplate::query()->where('store_id', $storeId)->where('template', $key)->value('html')
            ?? $this->design($key);
    }

    /** The certificate as shown, emailed and printed. $html: an unsaved edit to preview. */
    public function render(GiftCertificate $certificate, ?string $html = null): string
    {
        $storeId = (int) $certificate->store_id;
        $key = in_array($certificate->template, self::keys(), true) ? $certificate->template : 'general';
        $store = app(TransactionalEmailService::class)->storeContext($storeId)['store'] ?? [];
        $name = trim((string) ($store['name'] ?? ''));
        $logo = trim((string) ($store['logo_url'] ?? ''));

        $values = [
            '%%GLOBAL_HeaderLogo%%'                => $logo !== '' ? '<img src="' . e($logo) . '" alt="' . e($name) . '" style="max-width:220px;max-height:80px">' : e($name),
            '%%GLOBAL_GiftCertificateTo%%'         => e((string) $certificate->recipient_name),
            '%%GLOBAL_GiftCertificateFrom%%'       => e((string) $certificate->sender_name),
            '%%GLOBAL_GiftCertificateMessage%%'    => nl2br(e((string) $certificate->message)),
            '%%GLOBAL_GiftCertificateAmount%%'     => e(self::money($certificate, (float) $certificate->amount)),
            '%%GLOBAL_GiftCertificateCode%%'       => e((string) $certificate->code),
            '%%GLOBAL_GiftCertificateExpiryInfo%%' => $certificate->expires_at
                ? 'This gift certificate expires on ' . e((string) StoreFormat::date($certificate->expires_at, $storeId)) . '.'
                : '',
            '%%LNG_GiftCertificate%%'              => 'Gift Certificate',
            '%%LNG_GiftCertificateCode%%'          => 'Your gift certificate code',
            '%%LNG_GiftCertificateTo%%'            => 'To',
            '%%LNG_GiftCertificateFrom%%'          => 'From',
            '%%LNG_RedeemGiftCertificate%%'        => 'To redeem this gift certificate, enter its code at checkout' . ($name !== '' ? ' at ' . e($name) : '') . '.',
        ];

        // One pass: a value that looks like a placeholder is never replaced.
        return strtr($html ?? $this->html($storeId, $key), $values);
    }

    public static function money(GiftCertificate $certificate, float $amount): string
    {
        return app(CurrencyPrecision::class)->format($amount, (int) $certificate->store_id, $certificate->currency_code);
    }

    private function design(string $key): string
    {
        [, $headline, $colour] = self::DESIGNS[$key] ?? self::DESIGNS['general'];

        return <<<HTML
        <!DOCTYPE html>
        <html>
        <head><meta charset="utf-8"><title>%%LNG_GiftCertificate%%</title></head>
        <body style="margin:0;padding:24px;background:#f4f4f4;font-family:DejaVu Sans,Arial,Helvetica,sans-serif;color:#333333">
        <table width="560" align="center" cellpadding="0" cellspacing="0" style="background:#ffffff;border:2px solid {$colour}">
        <tr><td align="center" style="padding:20px;font-size:22px;font-weight:bold">%%GLOBAL_HeaderLogo%%</td></tr>
        <tr><td align="center" style="height:134px;background:{$colour};color:#ffffff;font-size:32px;font-weight:bold">{$headline}</td></tr>
        <tr><td align="center" style="padding:24px 24px 0;font-size:20px">%%LNG_GiftCertificate%%</td></tr>
        <tr><td align="center" style="padding:8px 24px;font-size:36px;font-weight:bold;color:{$colour}">%%GLOBAL_GiftCertificateAmount%%</td></tr>
        <tr><td style="padding:8px 32px;font-size:14px"><strong>%%LNG_GiftCertificateTo%%:</strong> %%GLOBAL_GiftCertificateTo%%</td></tr>
        <tr><td style="padding:8px 32px;font-size:14px"><strong>%%LNG_GiftCertificateFrom%%:</strong> %%GLOBAL_GiftCertificateFrom%%</td></tr>
        <tr><td style="padding:8px 32px;font-size:14px">%%GLOBAL_GiftCertificateMessage%%</td></tr>
        <tr><td align="center" style="padding:16px 32px 4px;font-size:13px">%%LNG_GiftCertificateCode%%</td></tr>
        <tr><td align="center" style="padding:0 32px 16px;font-size:22px;font-weight:bold;letter-spacing:1px">%%GLOBAL_GiftCertificateCode%%</td></tr>
        <tr><td align="center" style="padding:0 32px 24px;font-size:12px;color:#666666">%%LNG_RedeemGiftCertificate%%<br>%%GLOBAL_GiftCertificateExpiryInfo%%</td></tr>
        </table>
        </body>
        </html>
        HTML;
    }
}
