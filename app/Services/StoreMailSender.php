<?php

namespace App\Services;

use App\Mail\TransactionalTemplatedMail;
use App\Models\Store;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Sends marketing emails (abandoned cart, gift certificates) from the
 * store's own address, as BigCommerce does: the From address is the email of
 * the store profile. If the mail server refuses that sender, the email goes
 * out from the platform address with the store as Reply-To, so it is never lost.
 */
class StoreMailSender
{
    /** From / Reply-To headers of a store; empty when its profile has no email. */
    public function headers(int $storeId): array
    {
        $store = Store::on('central')->where('legacy_store_id', $storeId)->first()
            ?? Store::on('central')->whereNull('legacy_store_id')->find($storeId);
        $email = trim((string) ($store?->email ?? ''));

        return filter_var($email, FILTER_VALIDATE_EMAIL)
            ? ['from_email' => $email, 'from_name' => trim((string) $store->name), 'reply_to' => $email]
            : [];
    }

    /**
     * @param array{subject: string, html: string, text?: ?string} $email
     * @param array $headers headers set in the email's own template; they win over the store profile
     */
    public function send(int $storeId, string $to, array $email, array $headers = [], array $attachments = []): void
    {
        $headers = array_filter($headers) + $this->headers($storeId);
        $mail = fn (array $headerBag) => new TransactionalTemplatedMail(
            $email['subject'], $email['html'], $email['text'] ?? null, $headerBag, $attachments, storeId: $storeId
        );

        try {
            Mail::to($to)->send($mail($headers));
        } catch (TransportExceptionInterface $e) {
            if (empty($headers['from_email'])) {
                throw $e;
            }
            Log::warning('The mail server refused the store address as sender; the platform address is used.', [
                'store_id' => $storeId, 'error' => $e->getMessage(),
            ]);
            Mail::to($to)->send($mail(array_diff_key($headers, ['from_email' => true])));
        }
    }
}
