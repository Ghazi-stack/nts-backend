<?php

namespace App\Mail;

use App\Models\Store;
use App\Services\StoreMiscellaneousSettings;
use App\Services\TransactionalEmailService;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

abstract class StoreMailable extends Mailable
{
    /**
     * Whether this email goes through the store's own SMTP server when the
     * store set one (Settings > Miscellaneous > Use SMTP Server). Staff
     * security emails (2FA codes, staff password reset, store access,
     * ownership transfer) turn this off, so a broken store SMTP server can
     * never lock staff out of the dashboard.
     */
    protected bool $usesStoreSmtp = true;

    /** From address used with the store's SMTP server (set while sending). */
    private ?string $storeSmtpFrom = null;

    /**
     * Sends through the store's own SMTP server when the store chose "Let me
     * specify my own SMTP server details"; otherwise exactly as before
     * (default mailer from .env). If the store's server refuses the email,
     * it is sent with the default mail settings so it is never lost.
     */
    public function send($mailer)
    {
        $storeId = $this->usesStoreSmtp ? $this->mailStoreId() : null;

        if (!$storeId) {
            return parent::send($mailer);
        }

        try {
            $settings = app(StoreMiscellaneousSettings::class);
            $config = $settings->smtpMailerConfig($storeId);
        } catch (\Throwable $e) {
            $config = null;
        }

        if (!$config) {
            return parent::send($mailer);
        }

        // build() runs again on a retry; keep an unbuilt copy so nothing
        // (attachments, cc, bcc) is added twice.
        $pristine = clone $this;

        try {
            $this->storeSmtpFrom = $settings->smtpFromAddress($storeId);

            return parent::send($this->storeSmtpMailer($storeId, $config));
        } catch (TransportExceptionInterface $e) {
            Log::warning('Store SMTP server failed; email sent with the default mail settings', [
                'store_id' => $storeId,
                'mailable' => static::class,
                'host'     => $config['host'] ?? null,
                'error'    => $e->getMessage(),
            ]);

            $pristine->usesStoreSmtp = false;

            return $pristine->send($mailer);
        }
    }

    /**
     * With the store's SMTP server, an email that would go out from the
     * platform address is sent from the store's own address instead (most
     * SMTP servers reject a sender they do not own). A From address set in
     * the store's template is kept.
     */
    protected function buildFrom($message)
    {
        parent::buildFrom($message);

        if ($this->storeSmtpFrom) {
            $platformFrom = strtolower(trim((string) config('mail.from.address')));
            $current = $message->getFrom()[0] ?? null;

            if (!$current || strtolower($current->getAddress()) === $platformFrom) {
                $message->from($this->storeSmtpFrom, $current?->getName() ?: null);
            }
        }

        return $this;
    }

    /**
     * Legacy (tenant) store id this email belongs to: the mail's central
     * store record first, then its store id, then the current request's store.
     */
    protected function mailStoreId(): ?int
    {
        if (isset($this->store) && $this->store instanceof Store) {
            $id = (int) ($this->store->legacy_store_id ?: $this->store->id);
            if ($id > 0) {
                return $id;
            }
        }

        foreach (['storeId', 'templateStoreId'] as $property) {
            if (isset($this->{$property}) && is_numeric($this->{$property}) && (int) $this->{$property} > 0) {
                return (int) $this->{$property};
            }
        }

        try {
            $current = current_store_id();
        } catch (\Throwable $e) {
            $current = null;
        }

        return is_numeric($current) && (int) $current > 0 ? (int) $current : null;
    }

    /**
     * A mailer for the store's SMTP server. The name includes a hash of the
     * settings, so a changed server is never served from the mail manager's
     * cache in a long-running queue worker.
     */
    private function storeSmtpMailer(int $storeId, array $config): \Illuminate\Contracts\Mail\Mailer
    {
        $name = 'store_smtp_' . $storeId . '_' . substr(sha1(json_encode($config)), 0, 16);

        if (!config()->has('mail.mailers.' . $name)) {
            config(['mail.mailers.' . $name => $config]);
        }

        return app('mail.manager')->mailer($name);
    }

    protected function setStoreSender(?Store $store): static
    {
        return $this->from(
            config('mail.from.address'),
            $store?->name ?: platform_name()
        );
    }

    /**
     * The store's own URL (central stores.base_url), with a scheme, or null
     * when the store has none. base_url may be saved without a scheme
     * ("serverblink.com"), which an email client would treat as a relative
     * link; it is normalized the same way as store_frontend_url(). Never
     * another store's URL: a store without one has no link.
     */
    protected function storeUrl(?Store $store): ?string
    {
        $url = rtrim(trim((string) ($store?->base_url ?? '')), '/');

        if ($url === '') {
            return null;
        }

        return preg_match('#^https?://#i', $url) ? $url : 'https://' . $url;
    }

    protected function findStoreByLegacyId(int $legacyStoreId): Store
    {
        return Store::on('central')
            ->where('legacy_store_id', $legacyStoreId)
            ->firstOrFail();
    }

    /**
     * Builds this email from the store's dashboard template
     * (Dashboard > Marketing > Transactional Emails) when one exists.
     *
     * Returns false when the store has no usable template or it fails to
     * render; the caller then builds its default Blade email, so the email
     * is always sent.
     *
     * @param int|string|null   $templateStoreId store_id used by transactional_email_templates
     * @param callable(): array $context          template data, built only if a template exists
     */
    protected function buildFromStoreTemplate(?Store $store, $templateStoreId, string $key, callable $context): bool
    {
        $rendered = app(TransactionalEmailService::class)
            ->renderForMail($templateStoreId, $key, $context);

        if ($rendered === null) {
            return false;
        }

        $headers = $rendered['headers'];

        $fromName = trim((string) ($headers['from_name'] ?? ''));
        $fromEmail = trim((string) ($headers['from_email'] ?? ''));

        $this->from(
            $fromEmail !== '' ? $fromEmail : config('mail.from.address'),
            $fromName !== '' ? $fromName : ($store?->name ?: platform_name())
        );

        if ($rendered['subject'] !== '') {
            $this->subject($rendered['subject']);
        }

        $this->html($rendered['html']);

        foreach (['replyTo' => 'reply_to', 'cc' => 'cc', 'bcc' => 'bcc'] as $method => $field) {
            foreach ($this->splitAddressList($headers[$field] ?? null) as $address) {
                $this->{$method}($address);
            }
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function splitAddressList(?string $value): array
    {
        if (!$value) {
            return [];
        }

        $parts = array_map('trim', explode(',', str_replace([';', "\n", "\r", "\t"], ',', $value)));

        return array_values(array_filter(
            $parts,
            fn ($address) => $address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL)
        ));
    }
}
