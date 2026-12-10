<?php

namespace App\Services;

use App\Models\CentralUser;
use App\Mail\TwoFactorOtpMail;
use App\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorService
{
    protected Google2FA $google2fa;

    public function __construct()
    {
        $this->google2fa = new Google2FA();
    }

    // ─────────────────────────────────────────────────────────────
    //  EMAIL OTP
    // ─────────────────────────────────────────────────────────────

    // public function sendEmailOtp(CentralUser $user): bool
    // {
    //     $otp       = str_pad(random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    //     $expiresAt = now()->addMinutes(10);

    //     $user->update([
    //         'two_factor_otp'            => bcrypt($otp),
    //         'two_factor_otp_expires_at' => $expiresAt,
    //     ]);

    //     $storeId = $user->store_id;

    //     if (!$storeId) {
    //         throw new \RuntimeException(
    //             'Cannot send OTP: no store is associated with this user.'
    //         );
    //     }

    //     Mail::to($user->email)->send(new TwoFactorOtpMail($otp, $user->name, (int) $storeId));

    //     return true;
    // }

    // public function sendEmailOtp(CentralUser $user, ?int $storeId = null): bool
    // {
    //     $otp = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

    //     $user->update([
    //         'two_factor_otp' => bcrypt($otp),
    //         'two_factor_otp_expires_at' => now()->addMinutes(10),
    //     ]);

    //     // Preserve the existing store-specific email behavior.
    //     $storeId = $storeId ?? ($user->store_id ?? null);

    //     Mail::to($user->email)->send(
    //         new TwoFactorOtpMail($otp, $user->name, $storeId)
    //     );

    //     return true;
    // }

    // public function verifyEmailOtp(CentralUser $user, string $otp): bool
    // {
    //     if (!$user->two_factor_otp_expires_at || now()->isAfter($user->two_factor_otp_expires_at)) {
    //         return false;
    //     }

    //     if (!password_verify($otp, $user->two_factor_otp)) {
    //         return false;
    //     }

    //     $user->update([
    //         'two_factor_otp'            => null,
    //         'two_factor_otp_expires_at' => null,
    //     ]);

    //     return true;
    // }

    // // ─────────────────────────────────────────────────────────────
    // //  AUTHENTICATOR APP (Google Authenticator / Authy)
    // // ─────────────────────────────────────────────────────────────

    // public function generateAuthenticatorSecret(CentralUser $user): array
    // {
    //     $secret = $this->google2fa->generateSecretKey();

    //     $user->update([
    //         'two_factor_secret'    => encrypt($secret),
    //         'two_factor_confirmed' => false,
    //     ]);

    //     $qrCodeUrl = $this->google2fa->getQRCodeUrl(
    //         config('app.name'),
    //         $user->email,
    //         $secret
    //     );

    //     return [
    //         'secret'      => $secret,
    //         'qr_code_url' => $qrCodeUrl,
    //     ];
    // }

    // public function confirmAuthenticatorSetup(CentralUser $user, string $code): bool
    // {
    //     if (!$user->two_factor_secret) {
    //         return false;
    //     }

    //     $secret = decrypt($user->two_factor_secret);
    //     $valid  = $this->google2fa->verifyKey($secret, $code);

    //     if ($valid) {
    //         $user->update(['two_factor_confirmed' => true]);
    //     }

    //     return $valid;
    // }

    // public function verifyAuthenticatorOtp(CentralUser $user, string $code): bool
    // {
    //     if (!$user->two_factor_secret || !$user->two_factor_confirmed) {
    //         return false;
    //     }

    //     $secret = decrypt($user->two_factor_secret);

    //     return $this->google2fa->verifyKey($secret, $code);
    // }

    // // ─────────────────────────────────────────────────────────────
    // //  PENDING LOGIN TOKEN (Cache)
    // // ─────────────────────────────────────────────────────────────

    // public function storePendingLogin(CentralUser $user): string
    // {
    //     $token = Str::uuid()->toString();

    //     Cache::put(
    //         '2fa_pending_' . $token,
    //         ['user_id' => $user->id],
    //         now()->addMinutes(15)
    //     );

    //     return $token;
    // }

    // public function getUserFromPendingToken(string $token): ?CentralUser
    // {
    //     $data = Cache::get('2fa_pending_' . $token);

    //     if (!$data) {
    //         return null;
    //     }

    //     return CentralUser::find($data['user_id']);
    // }

    // public function clearPendingToken(string $token): void
    // {
    //     Cache::forget('2fa_pending_' . $token);
    // }

     /**
     * $storeHash: the store the login is for (X-Store-Hash / storeHash of
     * the login request, as for the forgot-password email). The email is
     * sent as that store when the user owns it or is an active member of it.
     */
    public function sendEmailOtp(
        CentralUser $user,
        ?int $storeId = null,
        ?string $storeHash = null
    ): bool {
        $otp = str_pad(
            (string) random_int(0, 999999),
            6,
            '0',
            STR_PAD_LEFT
        );

        $user->update([
            'two_factor_otp' => bcrypt($otp),
            'two_factor_otp_expires_at' => now()->addMinutes(10),
        ]);

        Mail::to($user->email)->send(
            new TwoFactorOtpMail(
                $otp,
                $user->name,
                $this->emailStore($user, $storeId, $storeHash),
                $user->email
            )
        );

        return true;
    }

    /**
     * The store the verification email is sent as (sender name, header,
     * footer): the store the login is for ($storeHash), when the user owns
     * it or is an active member of it. Null when the login names no store
     * (or one the user does not belong to): the email is then sent as the
     * platform (config app.platform_name, "XLCommerce"), as BigCommerce
     * sends its login codes as "BigCommerce". A user with several stores
     * never gets the code under another store's name.
     *
     * $legacyStoreId (optional) picks a specific store by its legacy ID.
     */
    private function emailStore(CentralUser $user, ?int $legacyStoreId = null, ?string $storeHash = null): ?Store
    {
        try {
            if ($legacyStoreId) {
                $store = Store::on('central')->where('legacy_store_id', $legacyStoreId)->first();
                if ($store) {
                    return $store;
                }
            }

            return $this->userStore($user, $storeHash);
        } catch (\Throwable $e) {
            // The code must still be sent; only the store branding is lost.
            report($e);

            return null;
        }
    }

    /**
     * The store of $storeHash (the store the login is for, or the store open
     * in the dashboard) when the user owns it or is an active member of it.
     * Null when no store is named or the user does not belong to it; the
     * caller then uses the platform name.
     */
    private function userStore(CentralUser $user, ?string $storeHash = null): ?Store
    {
        if ($storeHash === null || trim($storeHash) === '') {
            return null;
        }

        $central = DB::connection('central');

        $ownedIds = $central->table('stores')
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id);

        $memberIds = $central->table('store_user')
            ->where('user_id', $user->id)
            ->pluck('store_id')
            ->merge(
                $central->table('user_permissions')
                    ->where('user_id', $user->id)
                    ->pluck('store_id')
            )
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->diff(StoreUserStatus::inactiveStoreIds((int) $user->id))
            ->sort()
            ->values();

        $store = Store::on('central')->where('store_hash', trim($storeHash))->first();
        if ($store && ($ownedIds->contains((int) $store->id) || $memberIds->contains((int) $store->id))) {
            return $store;
        }

        return null;
    }

    /**
     * The name shown for this account in the authenticator app
     * ("New Town Spares : user@example.com"): the store the setup is done
     * from, else the platform name (XLCommerce).
     * A colon separates issuer and account, so it is removed from the name.
     */
    private function authenticatorIssuer(CentralUser $user, ?string $storeHash): string
    {
        try {
            $name = trim((string) ($this->userStore($user, $storeHash)?->name ?? ''));
        } catch (\Throwable $e) {
            report($e);
            $name = '';
        }

        $name = trim(str_replace(':', ' ', $name));

        if ($name === '') {
            $name = trim(str_replace(':', ' ', platform_name()));
        }

        return $name !== '' ? $name : 'XLCommerce';
    }

    public function verifyEmailOtp(
        CentralUser $user,
        string $otp
    ): bool {
        if (
            !$user->two_factor_otp_expires_at ||
            now()->isAfter($user->two_factor_otp_expires_at)
        ) {
            return false;
        }

        if (
            !$user->two_factor_otp ||
            !password_verify($otp, $user->two_factor_otp)
        ) {
            return false;
        }

        $user->update([
            'two_factor_otp' => null,
            'two_factor_otp_expires_at' => null,
        ]);

        return true;
    }

    // AUTHENTICATOR APP (Google Authenticator / Authy)

    /**
     * $storeHash: the store open in the dashboard (X-Store-Hash), used for
     * the name shown in the authenticator app when the user belongs to it.
     */
    public function generateAuthenticatorSecret(
        CentralUser $user,
        ?string $storeHash = null
    ): array {
        $secret = $this->google2fa->generateSecretKey();

        $user->update([
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed' => false,
        ]);

        // Shown in the app as "<store name> : <email>" (was "Laravel : <email>").
        $qrCodeUrl = $this->google2fa->getQRCodeUrl(
            $this->authenticatorIssuer($user, $storeHash),
            $user->email,
            $secret
        );

        return [
            'secret' => $secret,
            'qr_code_url' => $qrCodeUrl,
        ];
    }

    public function confirmAuthenticatorSetup(
        CentralUser $user,
        string $code
    ): bool {
        if (!$user->two_factor_secret) {
            return false;
        }

        $secret = decrypt($user->two_factor_secret);

        $valid = $this->google2fa->verifyKey(
            $secret,
            $code
        );

        if ($valid) {
            $user->update([
                'two_factor_confirmed' => true,
            ]);
        }

        return $valid;
    }

    public function verifyAuthenticatorOtp(
        CentralUser $user,
        string $code
    ): bool {
        if (
            !$user->two_factor_secret ||
            !$user->two_factor_confirmed
        ) {
            return false;
        }

        $secret = decrypt($user->two_factor_secret);

        return $this->google2fa->verifyKey(
            $secret,
            $code
        );
    }

    // PENDING LOGIN TOKEN (Cache)

    /**
     * $storeHash: the store the login is for, kept so "Resend OTP" sends
     * the code as the same store.
     */
    public function storePendingLogin(
        CentralUser $user,
        ?string $storeHash = null
    ): string {
        $token = Str::uuid()->toString();

        Cache::put(
            '2fa_pending_' . $token,
            ['user_id' => $user->id, 'store_hash' => $storeHash],
            now()->addMinutes(15)
        );

        return $token;
    }

    /** The store hash the pending login was made for, or null. */
    public function getPendingStoreHash(
        string $token
    ): ?string {
        $storeHash = Cache::get('2fa_pending_' . $token)['store_hash'] ?? null;

        return is_string($storeHash) && $storeHash !== '' ? $storeHash : null;
    }

    public function getUserFromPendingToken(
        string $token
    ): ?CentralUser {
        $data = Cache::get('2fa_pending_' . $token);

        if (!$data) {
            return null;
        }

        return CentralUser::find($data['user_id']);
    }

    public function clearPendingToken(
        string $token
    ): void {
        Cache::forget('2fa_pending_' . $token);
    }
}
