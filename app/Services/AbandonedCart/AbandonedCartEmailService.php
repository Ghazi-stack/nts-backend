<?php

namespace App\Services\AbandonedCart;

use App\Models\AbandonedCartEmailLog;
use App\Models\AbandonedCartEmailPhrase;
use App\Models\AbandonedCartEmailSetting;
use App\Models\AbandonedCartEmailTemplate;
use App\Models\CouponCode;
use App\Models\StoreSetting;
use App\Services\EmailTemplateEngine;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Abandoned cart saver emails (BigCommerce: Marketing > Abandoned cart
 * emails): the store switch, its templates, rendering and API payloads.
 */
class AbandonedCartEmailService
{
    /** BigCommerce: "You can have up to 3 emails enabled at any one time." */
    public const MAX_ENABLED = 3;

    /** "Send in" limits: 1 to 23 hours, or 1 to 10 days. */
    public const MAX_HOURS = 23;
    public const MAX_DAYS = 10;

    /**
     * The store's settings row, created on first use. The first time, the
     * three default templates (1 hour, 1 day, 2 days) are created as well,
     * enabled, as BigCommerce stores start with them. A store that deletes
     * them does not get them back.
     */
    public function settings(int $storeId): AbandonedCartEmailSetting
    {
        $setting = AbandonedCartEmailSetting::where('store_id', $storeId)->first();

        if ($setting && $setting->defaults_seeded_at !== null) {
            return $setting;
        }

        return DB::connection('tenant')->transaction(function () use ($storeId) {
            $setting = AbandonedCartEmailSetting::where('store_id', $storeId)->lockForUpdate()->first();

            if (!$setting) {
                try {
                    AbandonedCartEmailSetting::create(['store_id' => $storeId, 'enabled' => true]);
                } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
                    // Created by a concurrent request; lock that row below.
                }
                $setting = AbandonedCartEmailSetting::where('store_id', $storeId)->lockForUpdate()->firstOrFail();
            }

            if ($setting->defaults_seeded_at === null) {
                if (!AbandonedCartEmailTemplate::ofStore($storeId)->exists()) {
                    foreach (AbandonedCartDefaultTemplate::DEFAULT_TIMINGS as [$value, $unit]) {
                        $this->createTemplate($storeId, [
                            'send_in_value' => $value,
                            'send_in_unit'  => $unit,
                            'enabled'       => true,
                        ]);
                    }
                }

                $setting->update(['defaults_seeded_at' => now()]);
            }

            return $setting;
        });
    }

    /**
     * Creates a template. Missing subject, HTML and phrases come from the
     * built-in default.
     *
     * @param array<string, mixed>      $attributes column => value
     * @param array<string, string>|null $phrases   name => value, null = defaults
     */
    public function createTemplate(int $storeId, array $attributes, ?array $phrases = null, ?int $userId = null): AbandonedCartEmailTemplate
    {
        $template = AbandonedCartEmailTemplate::create(array_merge([
            'store_id'   => $storeId,
            'enabled'    => false,
            'subject'    => AbandonedCartDefaultTemplate::SUBJECT,
            'body_html'  => AbandonedCartDefaultTemplate::html(),
            'updated_by' => $userId,
        ], $attributes, ['store_id' => $storeId]));

        $defaults = AbandonedCartDefaultTemplate::phrases();

        foreach ($phrases ?? $defaults as $name => $value) {
            AbandonedCartEmailPhrase::create([
                'template_id'  => $template->id,
                'phrase_name'  => $name,
                'phrase_value' => (string) $value,
                'is_system'    => array_key_exists($name, $defaults),
            ]);
        }

        return $template;
    }

    /** Copy of a template (disabled, with its phrases). */
    public function duplicate(AbandonedCartEmailTemplate $template, ?int $userId = null): AbandonedCartEmailTemplate
    {
        return DB::connection('tenant')->transaction(function () use ($template, $userId) {
            $copy = AbandonedCartEmailTemplate::create([
                'store_id'       => $template->store_id,
                'send_in_value'  => $template->send_in_value,
                'send_in_unit'   => $template->send_in_unit,
                'coupon_code_id' => $template->coupon_code_id,
                'enabled'        => false,
                'subject'        => $template->subject,
                'body_html'      => $template->body_html,
                'updated_by'     => $userId,
            ]);

            foreach ($template->phrases as $phrase) {
                AbandonedCartEmailPhrase::create([
                    'template_id'  => $copy->id,
                    'phrase_name'  => $phrase->phrase_name,
                    'phrase_value' => $phrase->phrase_value,
                    'is_system'    => $phrase->is_system,
                ]);
            }

            return $copy;
        });
    }

    /** Restores the built-in subject, HTML and phrases; custom phrases are removed. */
    public function resetToDefault(AbandonedCartEmailTemplate $template, ?int $userId = null): void
    {
        DB::connection('tenant')->transaction(function () use ($template, $userId) {
            $defaults = AbandonedCartDefaultTemplate::phrases();

            AbandonedCartEmailPhrase::where('template_id', $template->id)
                ->whereNotIn('phrase_name', array_keys($defaults))
                ->delete();

            foreach ($defaults as $name => $value) {
                AbandonedCartEmailPhrase::updateOrCreate(
                    ['template_id' => $template->id, 'phrase_name' => $name],
                    ['phrase_value' => $value, 'is_system' => true]
                );
            }

            $template->update([
                'subject'    => AbandonedCartDefaultTemplate::SUBJECT,
                'body_html'  => AbandonedCartDefaultTemplate::html(),
                'updated_by' => $userId,
            ]);
        });
    }

    /**
     * Why the template cannot be enabled with this timing, or null when it
     * can: at most three enabled templates, and no two enabled templates
     * sent at the same time.
     */
    public function enableError(int $storeId, int $sendInHours, ?int $exceptId = null): ?string
    {
        $enabled = AbandonedCartEmailTemplate::ofStore($storeId)
            ->where('enabled', true)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->get();

        if ($enabled->count() >= self::MAX_ENABLED) {
            return 'You can have up to ' . self::MAX_ENABLED . ' emails enabled at any one time. Disable another template first.';
        }

        $same = $enabled->first(fn (AbandonedCartEmailTemplate $t) => $t->sendInHours() === $sendInHours);
        if ($same) {
            return 'Another enabled template is already sent ' . $same->sendInLabel() . ' after the cart is abandoned.';
        }

        return null;
    }

    /**
     * The coupon to put in an email: enabled and not expired, else null.
     */
    public function usableCoupon(?CouponCode $coupon): ?CouponCode
    {
        if (!$coupon || !$coupon->enabled || trim((string) $coupon->couponCode) === '') {
            return null;
        }

        return $this->couponExpired($coupon) ? null : $coupon;
    }

    public function couponExpired(CouponCode $coupon): bool
    {
        $expiration = trim((string) ($coupon->expiration ?? ''));
        if ($expiration === '') {
            return false;
        }

        try {
            return Carbon::parse($expiration)->endOfDay()->isPast();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Renders a template.
     *
     * @param array<string, string>|null $phrases name => value; null = the template's phrases
     * @return array{subject: string, html: string, text: string}
     */
    public function render(?string $subject, ?string $html, array $phrases, array $data): array
    {
        $engine = new EmailTemplateEngine();

        $subject = $engine->render((string) $subject, $data, $phrases, false);
        $html = $engine->render((string) $html, $data, $phrases);
        $text = trim(html_entity_decode(strip_tags(preg_replace('#<(style|head)\b.*?</\1>#is', '', $html)), ENT_QUOTES, 'UTF-8'));
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/\n\s*\n+/", "\n\n", $text);

        return [
            'subject' => trim(preg_replace('/\s+/', ' ', $subject)),
            'html'    => $html,
            'text'    => trim($text),
        ];
    }

    /** @return array<string, string> name => value */
    public function phraseMap(AbandonedCartEmailTemplate $template): array
    {
        $map = [];
        foreach ($template->phrases as $phrase) {
            $map[$phrase->phrase_name] = (string) $phrase->phrase_value;
        }

        return $map;
    }

    /**
     * [{phraseName, phraseValue}] from a request as name => value, or null
     * when no phrases were sent.
     *
     * @return array<string, string>|null
     */
    public function phraseMapFromInput(?array $phrases): ?array
    {
        if (!$phrases) {
            return null;
        }

        $map = [];
        foreach ($phrases as $phrase) {
            $map[(string) $phrase['phraseName']] = (string) ($phrase['phraseValue'] ?? '');
        }

        return $map;
    }

    /** Miscellaneous store setting (Settings > Miscellaneous), with a default. */
    public function miscellaneous(int $storeId, string $key, $default)
    {
        try {
            $misc = StoreSetting::where('store_id', $storeId)->value('miscellaneous');
        } catch (\Throwable $e) {
            return $default;
        }

        if (is_string($misc)) {
            $misc = json_decode($misc, true);
        }

        if (!is_array($misc) || !array_key_exists($key, $misc)) {
            return $default;
        }

        return filter_var($misc[$key], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** @return array<int, int> template id => emails sent */
    public function sentCounts(int $storeId, array $templateIds): array
    {
        if ($templateIds === []) {
            return [];
        }

        return AbandonedCartEmailLog::where('store_id', $storeId)
            ->whereIn('template_id', $templateIds)
            ->where('status', AbandonedCartEmailLog::STATUS_SENT)
            ->groupBy('template_id')
            ->selectRaw('template_id, COUNT(*) AS sent')
            ->pluck('sent', 'template_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** API shape of a template (camelCase). */
    public function payload(AbandonedCartEmailTemplate $template, int $emailsSent, bool $withContent): array
    {
        $coupon = $template->relationLoaded('coupon') ? $template->coupon : null;

        $data = [
            'id'            => $template->id,
            'sendInValue'   => (int) $template->send_in_value,
            'sendInUnit'    => $template->send_in_unit,
            'sendInHours'   => $template->sendInHours(),
            'sendInLabel'   => $template->sendInLabel(),
            'couponCodeId'  => $template->coupon_code_id,
            'coupon'        => $coupon ? $this->couponPayload($coupon) : null,
            'emailsSent'    => $emailsSent,
            'enabled'       => (bool) $template->enabled,
            'status'        => $template->enabled ? 'enabled' : 'disabled',
            'createdAt'     => $template->created_at?->toIso8601String(),
            'updatedAt'     => $template->updated_at?->toIso8601String(),
        ];

        if ($withContent) {
            $data['subject'] = $template->subject;
            $data['bodyHtml'] = $template->body_html;
            $data['phrases'] = $template->phrases
                ->sortBy(fn ($p) => [$p->is_system ? 0 : 1, $p->id])
                ->values()
                ->map(fn (AbandonedCartEmailPhrase $p) => [
                    'id'          => $p->id,
                    'phraseName'  => $p->phrase_name,
                    'phraseValue' => (string) $p->phrase_value,
                    'isSystem'    => (bool) $p->is_system,
                ])
                ->all();
        }

        return $data;
    }

    public function couponPayload(CouponCode $coupon): array
    {
        $expired = $this->couponExpired($coupon);

        return [
            'id'         => $coupon->id,
            'name'       => (string) $coupon->couponName,
            'code'       => (string) $coupon->couponCode,
            'enabled'    => (bool) $coupon->enabled,
            'status'     => !$coupon->enabled ? 'disabled' : ($expired ? 'expired' : 'active'),
            'expiration' => $coupon->expiration,
        ];
    }

    /** @param Collection<int, AbandonedCartEmailTemplate> $templates */
    public function sortBySendIn(Collection $templates): Collection
    {
        return $templates->sortBy(fn (AbandonedCartEmailTemplate $t) => [$t->sendInHours(), $t->id])->values();
    }
}
