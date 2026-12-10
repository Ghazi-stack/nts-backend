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

    public function sendEmailOtp(
        CentralUser $user,
        ?int $storeId = null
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
                $this->emailStore($user, $storeId),
                $user->email
            )
        );

        return true;
    }

    /**
     * The store the verification email is sent as (sender name, logo,
     * footer). Login has no store selected, so it is the user's first own
     * store, else the first store they are an active member of. Null when
     * the user has no store: the email then uses the default sender.
     *
     * $legacyStoreId (optional) picks a specific store by its legacy ID.
     */
    private function emailStore(CentralUser $user, ?int $legacyStoreId = null): ?Store
    {
        try {
            if ($legacyStoreId) {
                $store = Store::on('central')->where('legacy_store_id', $legacyStoreId)->first();
                if ($store) {
                    return $store;
                }
            }

            $owned = Store::on('central')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->first();
            if ($owned) {
                return $owned;
            }

            $central = DB::connection('central');
            $memberStoreIds = $central->table('store_user')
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
                ->values()
                ->all();

            return $memberStoreIds
                ? Store::on('central')->whereIn('id', $memberStoreIds)->orderBy('id')->first()
                : null;
        } catch (\Throwable $e) {
            // The code must still be sent; only the store branding is lost.
            report($e);

            return null;
        }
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

    public function generateAuthenticatorSecret(
        CentralUser $user
    ): array {
        $secret = $this->google2fa->generateSecretKey();

        $user->update([
            'two_factor_secret' => encrypt($secret),
            'two_factor_confirmed' => false,
        ]);

        $qrCodeUrl = $this->google2fa->getQRCodeUrl(
            config('app.name'),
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

    public function storePendingLogin(
        CentralUser $user
    ): string {
        $token = Str::uuid()->toString();

        Cache::put(
            '2fa_pending_' . $token,
            ['user_id' => $user->id],
            now()->addMinutes(15)
        );

        return $token;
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
