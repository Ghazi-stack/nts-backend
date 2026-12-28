<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\StoreSetting;
use App\Services\StoreMiscellaneousSettings;
use Exception;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

class StoreSettingController extends Controller
{
    private function getStoreId()
    {
        $storeId = current_store_id();

        if (!$storeId) {
            abort(response()->json([
                'status' => false,
                'message' => 'Store not selected or token invalid.'
            ], 400));
        }

        return $storeId;
    }

    /**
     * Compare non-negative integer strings without risking PHP integer overflow.
     */
    private function compareOrderNumbers(string $left, string $right): int
    {
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');

        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;

        if (strlen($left) !== strlen($right)) {
            return strlen($left) <=> strlen($right);
        }

        return strcmp($left, $right) <=> 0;
    }

    
    public function store(Request $request)
    {
        $request->validate([
            'miscellaneous' => 'sometimes|nullable|array',
            'miscellaneous.startingOrderNumber' => [
                'sometimes',
                'required',
                'regex:/^[0-9]+$/',
            ],
            // Settings > Miscellaneous (all optional, so older clients keep working).
            'miscellaneous.reviewEmailDays'          => 'sometimes|nullable|integer|min:0|max:365',
            'miscellaneous.invoiceEmailRecipient'    => 'sometimes|nullable|string|max:2000',
            'miscellaneous.smtpServerOption'         => 'sometimes|nullable|string|in:default,custom,own,smtp',
            'miscellaneous.smtpHostname'             => 'sometimes|nullable|string|max:255',
            'miscellaneous.smtpUsername'             => 'sometimes|nullable|string|max:255',
            'miscellaneous.smtpPassword'             => 'sometimes|nullable|string|max:1000',
            'miscellaneous.smtpPort'                 => 'sometimes|nullable|integer|min:1|max:65535',
            'miscellaneous.administratorEmail'       => 'sometimes|required|email|max:255',
            'miscellaneous.throttleReviewsPerPeriod' => 'sometimes|nullable|integer|min:1|max:1000',
            'miscellaneous.throttlePeriodValue'      => 'sometimes|nullable|integer|min:1|max:1440',
            'miscellaneous.throttlePeriodUnit'       => 'sometimes|nullable|string|in:minutes,hours',
        ]);

        $miscellaneousErrors = $this->validateMiscellaneousRules($request->input('miscellaneous'));
        if ($miscellaneousErrors !== []) {
            return response()->json([
                'status'  => false,
                'message' => reset($miscellaneousErrors)[0],
                'errors'  => $miscellaneousErrors,
            ], 422);
        }

        try {
            // Always use the legacy tenant store ID.
            $storeId = current_store_id();

            $data = [
                'website'         => $request->input('website'),
                'display'         => $request->input('display'),
                'dateTimezone'    => $request->input('dateTimezone'),
                'miscellaneous'   => $request->input('miscellaneous'),
                'search'          => $request->input('search'),
                'securityPrivacy' => $request->input('securityPrivacy'),
                'urlStructure'    => $request->input('urlStructure'),
            ];

            DB::connection('tenant')->transaction(function () use ($storeId, $data, $request) {

                $setting = StoreSetting::where('store_id', $storeId)
                    ->lockForUpdate()
                    ->first();

                if (!$setting) {
                    $setting = new StoreSetting();
                    $setting->store_id = $storeId;
                }

                $incomingMiscellaneous = $request->input('miscellaneous');

                $incomingStart = is_array($incomingMiscellaneous)
                    ? ($incomingMiscellaneous['startingOrderNumber'] ?? null)
                    : null;

                if ($incomingStart !== null) {
                    $incomingStart = (string) $incomingStart;

                    $currentMiscellaneous = $setting->miscellaneous ?? [];
                    $currentStart = $currentMiscellaneous['startingOrderNumber'] ?? null;

                    $minimumAllowed = $currentStart !== null
                        ? (string) $currentStart
                        : null;

                    // Only inspect orders belonging to the current legacy store.
                    $highestAssigned = Order::where('store_id', $storeId)
                        ->whereNotNull('order_number')
                        ->whereRaw("order_number REGEXP '^[0-9]+$'")
                        ->orderByRaw('CAST(order_number AS DECIMAL(65, 0)) DESC')
                        ->value('order_number');

                    if ($highestAssigned !== null) {
                        $afterHighest = ltrim((string) $highestAssigned, '0');
                        $afterHighest = $afterHighest === '' ? '0' : $afterHighest;

                        $afterHighest = $this->incrementNumericString($afterHighest);

                        if (
                            $minimumAllowed === null ||
                            $this->compareOrderNumbers($afterHighest, $minimumAllowed) > 0
                        ) {
                            $minimumAllowed = $afterHighest;
                        }
                    }

                    \Log::info('Starting order number validation', [
                        'current_store_id' => $storeId,
                        'tenant_database' => DB::connection('tenant')->getDatabaseName(),
                        'settings_store_id' => $setting->store_id,
                        'current_starting_number' => $currentStart,
                        'highest_order_number' => $highestAssigned,
                        'minimum_allowed' => $minimumAllowed,
                        'incoming_starting_number' => $incomingStart,
                    ]);

                    if (
                        $minimumAllowed !== null &&
                        $this->compareOrderNumbers($incomingStart, $minimumAllowed) < 0
                    ) {
                        abort(response()->json([
                            'status' => false,
                            'message' => 'Starting order number cannot be lower than the current sequence. You can only increase it.',
                            'minimumAllowed' => $minimumAllowed,
                        ], 422));
                    }
                }

                // The SMTP password is write-only: stored encrypted, and the
                // saved one is kept when the request does not send a new one.
                if (is_array($data['miscellaneous'])) {
                    $data['miscellaneous'] = StoreMiscellaneousSettings::prepareForSave(
                        $data['miscellaneous'],
                        is_array($setting->miscellaneous) ? $setting->miscellaneous : []
                    );
                }

                $setting->fill($data);
                $setting->save();
            });

            app(StoreMiscellaneousSettings::class)->forget($storeId);

            $setting = StoreSetting::where('store_id', $storeId)->first();

            return response()->json([
                'status'  => true,
                'message' => 'Settings saved successfully',
                'data'    => $this->forDashboard($setting)
            ], 200);

        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            return $e->getResponse();

        } catch (\Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage()
            ], 500);
        }
    }


    /**
     * Increment an unsigned numeric string without integer overflow.
     */
    private function incrementNumericString(string $number): string
    {
        $digits = str_split($number);
        for ($i = count($digits) - 1; $i >= 0; $i--) {
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);
                return implode('', $digits);
            }
            $digits[$i] = '0';
        }

        return '1' . implode('', $digits);
    }

    public function index()
    {
        try {
            $storeId = $this->getStoreId();

            $settings = StoreSetting::where('store_id', $storeId)
                ->orderBy('id', 'desc')
                ->get()
                ->map(fn (StoreSetting $setting) => $this->forDashboard($setting));

            return response()->json([
                'status' => true,
                'data'   => $settings
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Storefront (public) store settings: same shape as index(), without
     * any SMTP server details.
     */
    public function publicIndex()
    {
        try {
            $storeId = $this->getStoreId();

            $settings = StoreSetting::where('store_id', $storeId)
                ->orderBy('id', 'desc')
                ->get()
                ->map(function (StoreSetting $setting) {
                    $setting->miscellaneous = StoreMiscellaneousSettings::forStorefront($setting->miscellaneous);
                    // This answer is public; the secret key is for the server only.
                    if (is_array($setting->securityPrivacy)) {
                        $setting->securityPrivacy = \Illuminate\Support\Arr::except($setting->securityPrivacy, ['recaptchaSecretKey']);
                    }

                    return $setting;
                });

            return response()->json([
                'status' => true,
                'data'   => $settings
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Something went wrong',
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * "Test SMTP Settings": connects and signs in to the SMTP server given in
     * the form (not saved yet). Without smtpPassword the saved password is
     * used. With testEmail, a test email is also sent there.
     */
    public function testSmtp(Request $request)
    {
        $input = \App\Support\ApiCase::camelInput($request->all());

        $validator = \Illuminate\Support\Facades\Validator::make($input, [
            'smtpHostname' => 'required|string|max:255',
            'smtpUsername' => 'nullable|string|max:255',
            'smtpPassword' => 'nullable|string|max:1000',
            'smtpPort'     => 'nullable|integer|min:1|max:65535',
            'testEmail'    => 'nullable|email|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status'  => false,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $validated = $validator->validated();
        $storeId = $this->getStoreId();

        $password = $validated['smtpPassword'] ?? null;
        if ($password === null || $password === '') {
            $saved = app(StoreMiscellaneousSettings::class)->all($storeId);
            $password = StoreMiscellaneousSettings::decryptPassword($saved[StoreMiscellaneousSettings::SMTP_PASSWORD_KEY] ?? null);
        }

        $config = StoreMiscellaneousSettings::buildSmtpConfig(
            $validated['smtpHostname'],
            $validated['smtpPort'] ?? null,
            $validated['smtpUsername'] ?? null,
            $password
        );

        $mailerName = 'store_smtp_test_' . $storeId . '_' . substr(sha1(json_encode($config) . microtime()), 0, 12);
        $testEmail = $validated['testEmail'] ?? null;

        try {
            config(['mail.mailers.' . $mailerName => $config]);
            $mailer = app('mail.manager')->mailer($mailerName);

            $transport = $mailer->getSymfonyTransport();
            if ($transport instanceof EsmtpTransport) {
                // Connects, starts TLS and signs in: throws when any step fails.
                $transport->start();
            }

            if ($testEmail) {
                $from = StoreMiscellaneousSettings::validEmail($validated['smtpUsername'] ?? null)
                    ?? app(StoreMiscellaneousSettings::class)->administratorEmail($storeId)
                    ?? config('mail.from.address');

                $mailer->raw(
                    'This is a test email from your store. Your SMTP server settings work.',
                    function ($message) use ($testEmail, $from) {
                        $message->to($testEmail)
                            ->from($from, current_store_registry()->name ?? platform_name())
                            ->subject('SMTP settings test');
                    }
                );
            }

            if ($transport instanceof EsmtpTransport) {
                $transport->stop();
            }

            return response()->json([
                'status'  => true,
                'message' => $testEmail
                    ? 'Connected to the SMTP server and sent a test email to ' . $testEmail . '.'
                    : 'Connected to the SMTP server successfully.',
                'data'    => [
                    'connected'     => true,
                    'testEmailSent' => (bool) $testEmail,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => false,
                'message' => 'Could not connect to the SMTP server: ' . $e->getMessage(),
                'data'    => [
                    'connected'     => false,
                    'testEmailSent' => false,
                ],
            ], 422);
        } finally {
            app('mail.manager')->purge($mailerName);
            config(['mail.mailers.' . $mailerName => null]);
        }
    }

    /**
     * Rules that span several Miscellaneous fields. Errors are keyed like
     * Laravel validation errors.
     *
     * @return array<string, array<int, string>>
     */
    private function validateMiscellaneousRules($miscellaneous): array
    {
        if (!is_array($miscellaneous)) {
            return [];
        }

        $errors = [];

        if (array_key_exists('invoiceEmailRecipient', $miscellaneous)) {
            $invalid = StoreMiscellaneousSettings::invalidEmails($miscellaneous['invoiceEmailRecipient']);
            if ($invalid !== []) {
                $errors['miscellaneous.invoiceEmailRecipient'][] = 'Invalid email address: ' . implode(', ', $invalid) . '.';
            }
        }

        if (StoreMiscellaneousSettings::bool($miscellaneous['forwardOrderInvoices'] ?? false)
            && StoreMiscellaneousSettings::emailList($miscellaneous['invoiceEmailRecipient'] ?? null) === []) {
            $errors['miscellaneous.invoiceEmailRecipient'][] = 'Enter at least one email address to forward order invoices to.';
        }

        if (StoreMiscellaneousSettings::isCustomSmtpOption($miscellaneous['smtpServerOption'] ?? null)
            && trim((string) ($miscellaneous['smtpHostname'] ?? '')) === '') {
            $errors['miscellaneous.smtpHostname'][] = 'The SMTP hostname is required when using your own SMTP server.';
        }

        return $errors;
    }

    /**
     * A settings row as returned to the dashboard: the SMTP password is
     * never returned, only whether one is saved (smtpPasswordSet).
     */
    private function forDashboard(?StoreSetting $setting): ?StoreSetting
    {
        if ($setting) {
            $setting->miscellaneous = StoreMiscellaneousSettings::forDashboard($setting->miscellaneous);
        }

        return $setting;
    }

    public function getWebsiteSeo()
    {
        try {
            $storeId = $this->getStoreId();

            $setting = StoreSetting::where('store_id', $storeId)
                ->orderBy('id', 'desc')
                ->first();

            if (!$setting) {
                return response()->json([
                    'status' => false,
                    'message' => 'Store setting not found.'
                ], 404);
            }

            $website = is_string($setting->website) ? json_decode($setting->website, true) : $setting->website;

            return response()->json([
                'status' => true,
                'data' => [
                    'homePageTitle'   => $website['homePageTitle'] ?? null,
                    'metaKeywords'    => $website['metaKeywords'] ?? null,
                    'metaDescription' => $website['metaDescription'] ?? null,
                    'wwwRedirect'     => $website['wwwRedirect'] ?? null,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'status' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
