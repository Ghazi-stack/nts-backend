<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\GiftCertificate;
use App\Models\GiftCertificateSetting;
use App\Models\GiftCertificateTemplate;
use App\Services\CurrencyPrecision;
use App\Services\GiftCertificates\GiftCertificateService;
use App\Services\GiftCertificates\GiftCertificateTemplates;
use App\Support\ApiCase;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Gift certificate settings (Marketing) and designs (Storefront). */
class GiftCertificateSettingController extends Controller
{
    public function __construct(private GiftCertificateService $service, private GiftCertificateTemplates $templates)
    {
    }

    /** GET /api/dashboard/gift-certificates/settings: one entry per currency the store charges in. */
    public function show(): JsonResponse
    {
        $storeId = (int) current_store_id();

        return response()->json([
            'status' => true,
            'data'   => [
                'currencies'  => $this->service->currencies($storeId)->map(fn ($currency) => self::row($this->service->setting($storeId, $currency->code)) + [
                    'isDefault' => (bool) $currency->is_default, 'currencySymbol' => $currency->symbol,
                ])->values(),
                'expiryUnits' => GiftCertificateSetting::EXPIRY_UNITS,
                'valueModes'  => [GiftCertificateSetting::VALUES_LIST, GiftCertificateSetting::VALUES_RANGE],
            ],
        ]);
    }

    /** PUT /api/dashboard/gift-certificates/settings: saves one currency. */
    public function update(Request $request): JsonResponse
    {
        $storeId = (int) current_store_id();
        $input = ApiCase::camelInput($request->all());
        $enabled = filter_var($input['isEnabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $mode = $input['valueMode'] ?? null;
        $validated = validator($input, [
            'currencyCode'    => ['required', 'string', Rule::in($this->service->currencies($storeId)->pluck('code')->all())],
            'isEnabled'       => 'required|boolean',
            'valueMode'       => 'required|in:list,range',
            'allowedValues'   => [Rule::requiredIf($enabled && $mode === 'list'), 'nullable', 'array', 'max:100'],
            'allowedValues.*' => 'required|numeric|gt:0|max:999999999',
            'minimumValue'    => [Rule::requiredIf($enabled && $mode === 'range'), 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'maximumValue'    => [Rule::requiredIf($enabled && $mode === 'range'), 'nullable', 'numeric', 'gt:0', 'max:999999999'],
            'expires'         => 'required|boolean',
            'expiryNumber'    => 'required_if:expires,true,1|nullable|integer|min:1|max:1000',
            'expiryUnit'      => 'required_if:expires,true,1|nullable|in:days,weeks,months,years',
        ])->validate();
        if (isset($validated['minimumValue'], $validated['maximumValue']) && $validated['minimumValue'] > $validated['maximumValue']) {
            throw ValidationException::withMessages(['maximumValue' => ['The maximum value must not be lower than the minimum value.']]);
        }

        $decimals = app(CurrencyPrecision::class)->decimals($storeId, $validated['currencyCode']);
        $values = collect($validated['allowedValues'] ?? [])->map(fn ($value) => round((float) $value, $decimals))->filter()->unique()->sort()->values()->all();
        $setting = GiftCertificateSetting::query()->updateOrCreate(
            ['store_id' => $storeId, 'currency_code' => strtoupper($validated['currencyCode'])],
            [
                'is_enabled'     => $validated['isEnabled'],
                'value_mode'     => $validated['valueMode'],
                'allowed_values' => $values,
                'minimum_value'  => $validated['minimumValue'] ?? null,
                'maximum_value'  => $validated['maximumValue'] ?? null,
                'expires'        => $validated['expires'],
                'expiry_number'  => $validated['expiryNumber'] ?? null,
                'expiry_unit'    => $validated['expiryUnit'] ?? null,
            ]
        );

        return response()->json(['status' => true, 'message' => 'Gift certificate settings saved.', 'data' => self::row($setting)]);
    }

    /** GET /api/dashboard/gift-certificates/templates */
    public function templates(): JsonResponse
    {
        return response()->json(['status' => true, 'data' => [
            'templates' => $this->templates->list((int) current_store_id()),
            'variables' => collect(GiftCertificateTemplates::VARIABLES)->map(fn ($text, $name) => ['name' => $name, 'description' => $text])->values(),
        ]]);
    }

    /** GET /api/dashboard/gift-certificates/templates/{template} */
    public function template(string $template): JsonResponse
    {
        return $this->known($template) ? $this->templateAnswer($template, 'Gift certificate template retrieved.') : $this->missing();
    }

    /** PUT /api/dashboard/gift-certificates/templates/{template} */
    public function updateTemplate(Request $request, string $template): JsonResponse
    {
        if (!$this->known($template)) {
            return $this->missing();
        }
        $validated = $request->validate(['html' => 'required|string|max:200000']);
        GiftCertificateTemplate::query()->updateOrCreate(['store_id' => (int) current_store_id(), 'template' => $template], ['html' => $validated['html']]);

        return $this->templateAnswer($template, 'Gift certificate template saved.');
    }

    /** POST /api/dashboard/gift-certificates/templates/{template}/restore */
    public function restoreTemplate(string $template): JsonResponse
    {
        if (!$this->known($template)) {
            return $this->missing();
        }
        GiftCertificateTemplate::query()->where('store_id', (int) current_store_id())->where('template', $template)->delete();

        return $this->templateAnswer($template, 'Gift certificate template restored.');
    }

    /** POST /api/dashboard/gift-certificates/templates/{template}/preview {html?} */
    public function previewTemplate(Request $request, string $template): JsonResponse
    {
        if (!$this->known($template)) {
            return $this->missing();
        }
        $validated = $request->validate(['html' => 'nullable|string|max:200000']);
        $storeId = (int) current_store_id();
        $sample = new GiftCertificate([
            'store_id' => $storeId, 'code' => 'ABCD-EFGH-JKLM-NPQR', 'amount' => 50, 'balance' => 50,
            'currency_code' => $this->service->currency($storeId, null)['code'] ?? 'USD', 'template' => $template,
            'sender_name' => 'Sender name', 'recipient_name' => 'Recipient name', 'message' => 'Your message appears here.',
            'expires_at' => now()->addYear(),
        ]);

        return response()->json(['status' => true, 'data' => ['html' => $this->templates->render($sample, $validated['html'] ?? null)]]);
    }

    public static function row(GiftCertificateSetting $setting): array
    {
        return [
            'currencyCode'  => $setting->currency_code,
            'isEnabled'     => (bool) $setting->is_enabled,
            'valueMode'     => $setting->value_mode,
            'allowedValues' => array_map('floatval', $setting->allowed_values ?? []),
            'minimumValue'  => $setting->minimum_value !== null ? (float) $setting->minimum_value : null,
            'maximumValue'  => $setting->maximum_value !== null ? (float) $setting->maximum_value : null,
            'expires'       => (bool) $setting->expires,
            'expiryNumber'  => $setting->expiry_number,
            'expiryUnit'    => $setting->expiry_unit,
        ];
    }

    private function known(string $template): bool
    {
        return in_array($template, GiftCertificateTemplates::keys(), true);
    }

    private function templateAnswer(string $template, string $message): JsonResponse
    {
        $storeId = (int) current_store_id();

        return response()->json(['status' => true, 'message' => $message, 'data' => collect($this->templates->list($storeId))->firstWhere('key', $template)
            + ['html' => $this->templates->html($storeId, $template)]]);
    }

    private function missing(): JsonResponse
    {
        return response()->json(['status' => false, 'message' => 'Gift certificate template not found.'], 404);
    }
}
