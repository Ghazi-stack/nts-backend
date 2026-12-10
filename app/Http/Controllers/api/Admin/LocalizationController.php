<?php

namespace App\Http\Controllers\api\Admin;

use App\Http\Controllers\Controller;
use App\Models\LocalizationSetting;
use App\Services\LocalizationService;
use App\Support\LocalizationOptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Throwable;
use Illuminate\Support\Str;

class LocalizationController extends Controller
{
    protected LocalizationService $localizationService;

    /**
     * Recursively convert response array keys to camelCase.
     */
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

    public function __construct(LocalizationService $localizationService)
    {
        $this->localizationService = $localizationService;
    }

    /**
     * GET: Fetch all localization settings.
     */
    public function index()
    {
        try {
            $settings = $this->localizationService->getSettings();

            return response()->json([
                'success' => true,
                'message' => 'Localization settings retrieved successfully.',
                'data' => $this->settingsPayload($settings),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }
    
    public function update(Request $request)
    {
        $validator = Validator::make($this->dropdownValues($request->all()), [
            'country' => 'required|array:defaultCountry,countryCode',
            'country.defaultCountry' => 'required|string|max:100',
            'country.countryCode' => 'required|string|size:2|alpha',

            // dropdownOptions (and the other read-only keys of the GET
            // response) are accepted so a client can send back what it
            // read; they are ignored.
            'physicalDimensions' => 'required|array:weightUnit,lengthUnit,thousandsToken,decimalToken,decimalPlaces,factoringDimension,dropdownOptions,'
                . 'weightUnitSelection,lengthUnitSelection,decimalPlacesSelection,factoringDimensionSelection',
            'physicalDimensions.weightUnit' => 'required|in:oz,lbs,g,kg,tonnes',
            'physicalDimensions.lengthUnit' => 'required|in:in,cm',
            'physicalDimensions.thousandsToken' => 'required|string|size:1',
            'physicalDimensions.decimalToken' => 'required|string|size:1|different:physicalDimensions.thousandsToken',
            'physicalDimensions.decimalPlaces' => 'required|integer|between:0,4',
            'physicalDimensions.factoringDimension' => 'required|in:product_depth,product_width,product_height',

            'dateTimezone' => 'required|array:timezone,dstEnabled,dateFormat,extendedDateTimeFormat,customDateFormat,customExtendedDateTimeFormat,'
                . 'dropdownOptions,timezoneLabel,timezoneSelection,dateFormatId,extendedDateTimeFormatId,dateFormatSelection,extendedDateTimeFormatSelection',
            'dateTimezone.timezone' => 'required|timezone',
            'dateTimezone.dstEnabled' => 'required|boolean',
            // A format identifier (dropdownOptions value), "custom", or -
            // for older clients - a PHP date format string.
            'dateTimezone.dateFormat' => 'required|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
            'dateTimezone.extendedDateTimeFormat' => 'required|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
            'dateTimezone.customDateFormat' => 'nullable|string|max:' . LocalizationOptions::DATE_FORMAT_MAX,
            'dateTimezone.customExtendedDateTimeFormat' => 'nullable|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $input = $validator->validated();

            // Selected formats: predefined identifier or custom. A custom
            // format is validated and kept separately for each field, also
            // while a predefined option is selected.
            $storedDateTimezone = $this->localizationService->getSettings()->date_timezone ?? [];
            $date = LocalizationOptions::resolveInput(
                'date',
                (string) $input['dateTimezone']['dateFormat'],
                $input['dateTimezone']['customDateFormat'] ?? null,
                $storedDateTimezone
            );
            $extended = LocalizationOptions::resolveInput(
                'extended',
                (string) $input['dateTimezone']['extendedDateTimeFormat'],
                $input['dateTimezone']['customExtendedDateTimeFormat'] ?? null,
                $storedDateTimezone
            );
            $formatErrors = [];
            foreach ([$date, $extended] as $resolved) {
                if ($resolved['error'] !== null) {
                    $formatErrors['dateTimezone.' . $resolved['error']['field']] = [$resolved['error']['message']];
                }
            }
            if ($formatErrors !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $formatErrors,
                ], 422);
            }

            // Convert camelCase request fields to snake_case
            // for the existing service and database structure.
            $validated = [
                'country' => [
                    'default_country' => $input['country']['defaultCountry'],
                    'country_code' => strtoupper($input['country']['countryCode']),
                ],

                'physical_dimensions' => [
                    'weight_unit' => $input['physicalDimensions']['weightUnit'],
                    'length_unit' => $input['physicalDimensions']['lengthUnit'],
                    'thousands_token' => $input['physicalDimensions']['thousandsToken'],
                    'decimal_token' => $input['physicalDimensions']['decimalToken'],
                    'decimal_places' => (int) $input['physicalDimensions']['decimalPlaces'],
                    'factoring_dimension' => $input['physicalDimensions']['factoringDimension'],
                ],

                // date_format / extended_date_time_format stay the PHP
                // formats every reader uses; the selection and the custom
                // formats are stored next to them.
                'date_timezone' => array_merge($storedDateTimezone, [
                    'timezone' => $input['dateTimezone']['timezone'],
                    'dst_enabled' => (bool) $input['dateTimezone']['dstEnabled'],
                    'date_format' => $date['format'],
                    'date_format_id' => $date['id'],
                    'custom_date_format' => $date['customFormat'],
                    'extended_date_time_format' => $extended['format'],
                    'extended_date_time_format_id' => $extended['id'],
                    'custom_extended_date_time_format' => $extended['customFormat'],
                ]),
            ];

            $settings = $this->localizationService->updateAllSettings(
                $validated
            );

            return $this->successResponse(
                'Localization settings updated successfully.',
                $settings
            );

        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }
    
    public function standardPhysicalDimensions(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'country' => 'required|string|size:2|alpha',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $data = $this->localizationService
                ->getStandardPhysicalDimensions(
                    strtoupper($validator->validated()['country'])
                );

            return response()->json([
                'success' => true,
                'message' => 'Standard physical dimensions retrieved successfully.',
                'data' => $this->physicalPayload($data, false),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }

    
    public function standardDateTimezone(Request $request)
    {
        $validator = Validator::make($request->query(), [
            'country' => 'required|string|size:2|alpha',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            $data = $this->localizationService
                ->getStandardDateTimezone(
                    strtoupper($validator->validated()['country'])
                );

            return response()->json([
                'success' => true,
                'message' => 'Standard date and timezone formats retrieved successfully.',
                'data' => $this->dateTimezonePayload($data, false),
            ]);
        } catch (Throwable $e) {
            return $this->errorResponse($e);
        }
    }



    /**
     * Standard success response.
     */
    private function successResponse(string $message, $settings)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $this->settingsPayload($settings),
        ]);
    }

    /**
     * The saved settings (unchanged keys) plus, per section, the dropdown
     * options and the readable selections.
     */
    private function settingsPayload(LocalizationSetting $settings): array
    {
        return [
            'country' => $this->toCamelCase($settings->country ?? []),
            'physicalDimensions' => $this->physicalPayload($settings->physical_dimensions ?? []),
            'dateTimezone' => $this->dateTimezonePayload($settings->date_timezone ?? []),
        ];
    }

    /**
     * Physical dimensions (saved or a country's standard ones): the values
     * as stored and their readable selections. The dropdown options are
     * only part of the main settings response ($withOptions).
     */
    private function physicalPayload(array $stored, bool $withOptions = true): array
    {
        $physical = $this->toCamelCase($stored);
        $physical += LocalizationOptions::physicalSelections($stored);
        if ($withOptions) {
            $physical['dropdownOptions'] = LocalizationOptions::physicalDimensionOptions();
        }

        return $physical;
    }

    /**
     * Date and timezone settings (saved or a country's standard ones): the
     * PHP formats and IANA zone as stored, the selected options (a format
     * matching no option is "custom"). The dropdown options are only part
     * of the main settings response ($withOptions).
     */
    private function dateTimezonePayload(array $stored, bool $withOptions = true): array
    {
        $dateTimezone = $this->toCamelCase($stored);
        $selections = [
            'date' => LocalizationOptions::selection('date', $stored),
            'extended' => LocalizationOptions::selection('extended', $stored),
        ];
        $describe = fn (array $selection) => [
            'type' => $selection['type'],
            'id' => $selection['id'],
            'value' => $selection['format'],
            'displayValue' => $selection['displayValue'],
            'label' => $selection['label'],
        ];

        $dateTimezone['timezoneLabel'] = LocalizationOptions::timezoneLabel($stored['timezone'] ?? null);
        $dateTimezone['timezoneSelection'] = LocalizationOptions::timezoneSelection($stored['timezone'] ?? null);
        $dateTimezone['dateFormatId'] = $selections['date']['id'];
        $dateTimezone['dateFormatSelection'] = $describe($selections['date']);
        $dateTimezone['customDateFormat'] = $selections['date']['customFormat'];
        $dateTimezone['extendedDateTimeFormatId'] = $selections['extended']['id'];
        $dateTimezone['extendedDateTimeFormatSelection'] = $describe($selections['extended']);
        $dateTimezone['customExtendedDateTimeFormat'] = $selections['extended']['customFormat'];
        if ($withOptions) {
            $dateTimezone['dropdownOptions'] = LocalizationOptions::dateTimezoneOptions();
        }

        return $dateTimezone;
    }

    /**
     * PUT input with dropdown fields sent as their labels (for example
     * "Pounds (LBS)" or "Hawaii (GMT -10:00)") mapped to their values, so
     * only machine values are validated and saved.
     */
    private function dropdownValues(array $input): array
    {
        $map = [
            'physicalDimensions.weightUnit' => 'weight',
            'physicalDimensions.lengthUnit' => 'length',
            'physicalDimensions.factoringDimension' => 'factoring',
            'dateTimezone.timezone' => 'timezone',
        ];
        foreach ($map as $key => $group) {
            if (\Illuminate\Support\Arr::has($input, $key)) {
                \Illuminate\Support\Arr::set($input, $key, LocalizationOptions::valueForLabel($group, \Illuminate\Support\Arr::get($input, $key)));
            }
        }

        return $input;
    }

    /**
     * Standard error response.
     */
    private function errorResponse(Throwable $e)
    {
        $status = $e instanceof InvalidArgumentException ? 422 : 500;

        report($e);

        return response()->json([
            'success' => false,
            'message' => $status === 422
                ? $e->getMessage()
                : 'Unable to process localization settings.',
            'errors' => (object) [],
        ], $status);
    }
}
