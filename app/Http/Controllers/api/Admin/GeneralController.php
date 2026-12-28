<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Currency;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Services\CurrencyCatalog;
use App\Services\CurrencyConverter;
use App\Services\CurrencyRateService;
use App\Services\PaymentSettingsService;
use App\Services\StripeCurrencyConnectionResolver;
use App\Services\LocalizationService;
use App\Support\LocalizationOptions;
use Illuminate\Support\Str;



use App\Http\Controllers\api\Web\StorefrontPaymentMethodController;

class GeneralController extends Controller
{
    protected LocalizationService $localizationService;

    public function __construct(LocalizationService $localizationService)
    {
        $this->localizationService = $localizationService;
    }
    /**
     * Store ID header se lo
     */
    private function getStoreId()
    {
        $storeId = current_store_id();

        if (!$storeId) {
            abort(response()->json([
                'status'  => false,
                'message' => 'Missing store-id in headers.',
            ], 400));
        }

        return $storeId;
    }

    private function toCamelCase(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            $newKey = is_string($key)
                ? Str::camel($key)
                : $key;

            $result[$newKey] = is_array($value)
                ? $this->toCamelCase($value)
                : $value;
        }

        return $result;
    }


        private function physicalPayload(array $stored, bool $withOptions = true): array
    {
        $physical = $this->toCamelCase($stored);


        return $physical;
    }

      public function getDefault()
    {
        $storeId = $this->getStoreId();

        $default = Currency::where('store_id', $storeId)
            ->where('is_default', true)
            ->where('enabled', true)
            ->first();
        $defaultLocalization  =  $this->localizationService->getSettings();

        if (!$default && !$defaultLocalization) {
            return response()->json([
                'status'  => false,
                'message' => 'No default Data found.',
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data'   => [
                'code'           => $default->code,
                'name'           => $default->name,
                'symbol'         => $default->symbol,
                'symbolLocation' => $default->symbol_location,
                'decimalToken'   => $default->decimal_token,
                'thousandsToken' => $default->thousands_token,
                'decimalPlaces'  => $default->decimal_places,
                'exchangeRate'   => $default->exchange_rate,
                'isDefault'      => $default->is_default,
                        'physicalDimensions'=>$this->physicalPayload($defaultLocalization->physical_dimensions ?? [], false),
                        'dateTimezone'=>$this->physicalPayload($defaultLocalization->date_timezone ?? [], false)


            ],
        ]);
    }
}
