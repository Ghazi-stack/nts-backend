<?php

namespace App\Services;

use App\Models\TransactionalEmailTemplate;
use Illuminate\Support\Facades\Log;

class TransactionalEmailService
{
    /**
     * Marker (a template comment, invisible in the email) that identifies a
     * template written for EmailTemplateEngine with real order/customer data.
     */
    public const LIVE_MARKER = '{{!-- email-engine:v2 --}}';

    /**
     * Templates that can never be disabled: without them customers could not
     * reset their password or sign in with an email link.
     */
    public const ALWAYS_ENABLED = ['password_reset', 'sign_in_link_request'];

    public static function isLiveTemplate(?string $html): bool
    {
        return $html !== null && str_contains($html, 'email-engine:v2');
    }

    public static function canDisable(string $key): bool
    {
        return !in_array($key, self::ALWAYS_ENABLED, true);
    }

    /**
     * Whether the store has this transactional email enabled.
     *
     * Fails open: if the store has no template row for the key, or the
     * lookup fails (e.g. no tenant connection), the email is still sent,
     * preserving the behavior from before templates could be disabled.
     */
    public function isEnabled($storeId, string $key): bool
    {
        if (!$storeId || !self::canDisable($key)) {
            return true;
        }

        try {
            $enabled = TransactionalEmailTemplate::ofStore((int) $storeId)
                ->key($key)
                ->value('enabled');
        } catch (\Throwable $e) {
            Log::warning('Transactional email enabled-check failed; sending anyway', [
                'store_id' => $storeId,
                'key'      => $key,
                'error'    => $e->getMessage(),
            ]);

            return true;
        }

        if ($enabled === null || (bool) $enabled) {
            return true;
        }

        Log::info('Transactional email skipped: template disabled', [
            'store_id' => $storeId,
            'key'      => $key,
        ]);

        return false;
    }

    public function get(int $storeId, string $key): TransactionalEmailTemplate
    {
        return TransactionalEmailTemplate::ofStore($storeId)
            ->key($key)
            ->with('phrases')
            ->firstOrFail();
    }

    /**
     * Renders a template with the Handlebars-style EmailTemplateEngine.
     *
     * Phrases are available as {{lang 'name'}} and, for templates written
     * before the engine existed, as plain {{name}} when no data value has
     * that name.
     */
    public function render(TransactionalEmailTemplate $tpl, array $data = []): array
    {
        $vars = array_merge($tpl->variables ?? [], $data);

        $phrases = [];
        foreach ($tpl->phrases as $phrase) {
            $phrases[$phrase->phrase_name] = (string) $phrase->phrase_value;
        }

        $engine = new EmailTemplateEngine();

        // Subject is plain text: no HTML escaping.
        $subject = $engine->render($tpl->subject ?? '', $vars, $phrases, false);
        $html    = $engine->render($tpl->body_html ?? '', $vars, $phrases);
        $text    = $tpl->body_text
            ? $engine->render($tpl->body_text, $vars, $phrases, false)
            : trim(html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8'));

        return [
            'subject' => trim(preg_replace('/\s+/', ' ', $subject)),
            'html'    => $html,
            'text'    => $text,
        ];
    }

    /**
     * Renders the store's template for a live email.
     *
     * Returns null when the store has no usable template (no row, empty
     * HTML) or rendering fails, so the caller can fall back to its Blade
     * view and the email is never lost. The enabled flag is NOT checked
     * here: send sites decide whether to send (see isEnabled()).
     *
     * @param callable(): array $context built lazily, only if a template exists
     * @return array{subject: string, html: string, text: string, headers: array}|null
     */
    public function renderForMail($storeId, string $key, callable $context): ?array
    {
        if (!$storeId) {
            return null;
        }

        try {
            $tpl = TransactionalEmailTemplate::ofStore((int) $storeId)
                ->key($key)
                ->with('phrases')
                ->first();

            if (!$tpl || trim((string) $tpl->body_html) === '') {
                return null;
            }

            // Templates seeded before the engine existed contain demo data
            // ("Demo Product", "John Doe"). Only templates written for the
            // engine (they carry LIVE_MARKER) are used for real emails.
            if (!self::isLiveTemplate($tpl->body_html)) {
                return null;
            }

            $rendered = $this->render($tpl, TransactionalEmailContext::withLegacyAliases($context()));

            if (trim(strip_tags($rendered['html'])) === '') {
                return null;
            }

            return $rendered + ['headers' => $this->headers($tpl)];
        } catch (\Throwable $e) {
            Log::warning('Transactional email template render failed; using default email', [
                'store_id' => $storeId,
                'key'      => $key,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Sends an email that exists only as a store template (no Blade
     * version): sent when the template is enabled AND live (v2+ marker).
     * Never throws: failures are logged so the caller's flow continues.
     *
     * With $useDefaultWhenNotLive, a store whose template is missing or not
     * live (old demo template) gets the built-in default template instead of
     * no email, the same way Blade-backed emails fall back to their view.
     *
     * @param callable(): array $context
     */
    public function sendTemplateOnly($storeId, string $key, ?string $to, callable $context, bool $useDefaultWhenNotLive = false): bool
    {
        if (!$storeId || !$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            if (!$this->isEnabled($storeId, $key)) {
                return false;
            }

            $rendered = $this->renderForMail($storeId, $key, $context);

            if ($rendered === null && $useDefaultWhenNotLive) {
                $rendered = $this->renderDefaultForMail($storeId, $key, $context);
            }

            if ($rendered === null) {
                return false;
            }

            \Illuminate\Support\Facades\Mail::to($to)->send(new \App\Mail\TransactionalTemplatedMail(
                $rendered['subject'],
                $rendered['html'],
                $rendered['text'],
                $rendered['headers'],
                storeId: (int) $storeId
            ));

            return true;
        } catch (\Throwable $e) {
            Log::error('Transactional email failed', [
                'store_id' => $storeId,
                'key'      => $key,
                'error'    => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Renders the built-in default (TransactionalEmailLiveTemplates) for a
     * store whose own template is missing or not live. Phrases the store
     * edited are kept, and from name / reply-to / cc / bcc come from the
     * store's row when it has one. Returns null when there is no default.
     *
     * @param callable(): array $context
     */
    public function renderDefaultForMail($storeId, string $key, callable $context): ?array
    {
        try {
            $row = TransactionalEmailTemplate::ofStore((int) $storeId)
                ->key($key)
                ->with('phrases')
                ->first();
        } catch (\Throwable $e) {
            $row = null;
        }

        try {
            $rendered = $this->renderDefault($key, TransactionalEmailContext::withLegacyAliases($context()), $row);
        } catch (\Throwable $e) {
            Log::warning('Transactional email default render failed', [
                'store_id' => $storeId,
                'key'      => $key,
                'error'    => $e->getMessage(),
            ]);

            return null;
        }

        if ($rendered !== null) {
            Log::info('Transactional email sent with built-in default template', [
                'store_id' => $storeId,
                'key'      => $key,
                'reason'   => $row ? 'template not live' : 'no template row',
            ]);
        }

        return $rendered;
    }

    /**
     * Renders the built-in default template for $key with $data (no database).
     * Non-empty phrase values from $row override the default phrases of the
     * same name; headers come from $row.
     *
     * @return array{subject: string, html: string, text: string, headers: array}|null
     */
    public function renderDefault(string $key, array $data, ?TransactionalEmailTemplate $row = null): ?array
    {
        $default = \Database\Seeders\TransactionalEmailLiveTemplates::all()[$key] ?? null;

        if (!$default) {
            return null;
        }

        $phrases = collect($default['phrases'])->pluck('phrase_value', 'phrase_name');

        foreach ($row?->phrases ?? [] as $phrase) {
            if ($phrases->has($phrase->phrase_name) && trim((string) $phrase->phrase_value) !== '') {
                $phrases[$phrase->phrase_name] = $phrase->phrase_value;
            }
        }

        $tpl = new TransactionalEmailTemplate([
            'key'       => $key,
            'subject'   => $default['subject'],
            'body_html' => $default['body_html'],
        ]);

        $tpl->setRelation('phrases', $phrases->map(
            fn($value, $name) => new \App\Models\TransactionalEmailPhrase(['phrase_name' => $name, 'phrase_value' => $value])
        )->values());

        $rendered = $this->render($tpl, $data);

        if (trim(strip_tags($rendered['html'])) === '') {
            return null;
        }

        return $rendered + ['headers' => $row ? $this->headers($row) : []];
    }

    /**
     * Store + logo context for template-only emails sent from controllers.
     */
    public function storeContext($storeId): array
    {
        $registry = \App\Models\Store::on('central')->where('legacy_store_id', $storeId)->first()
            ?? current_store_registry();
        $logoUrl = \App\Models\Logo::where('store_id', $storeId)->value('logo_url');

        return TransactionalEmailContext::base($registry, $logoUrl);
    }

    public function headers(TransactionalEmailTemplate $tpl): array
    {
        return [
            'from_name'  => $tpl->from_name,
            'from_email' => $tpl->from_email,
            'reply_to'   => $tpl->reply_to,
            'cc'         => $tpl->cc,
            'bcc'        => $tpl->bcc,
        ];
    }
}
