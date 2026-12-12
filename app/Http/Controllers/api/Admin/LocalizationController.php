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
    
    /**
     * PUT: partial update. Only the sections and fields that are sent are
     * changed; everything else keeps its saved value.
     */
    public function update(Request $request)
    {
        $validator = Validator::make($this->dropdownValues($request->all()), [
            'country' => 'required_without_all:physicalDimensions,dateTimezone|array:defaultCountry,countryCode',
            'country.defaultCountry' => 'sometimes|required|string|max:100',
            'country.countryCode' => 'sometimes|required|string|size:2|alpha',

            // dropdownOptions (and the other read-only keys of the GET
            // response) are accepted so a client can send back what it
            // read; they are ignored.
            'physicalDimensions' => 'sometimes|array:weightUnit,lengthUnit,thousandsToken,decimalToken,decimalPlaces,factoringDimension,dropdownOptions,'
                . 'weightUnitSelection,lengthUnitSelection,decimalPlacesSelection,factoringDimensionSelection',
            'physicalDimensions.weightUnit' => 'sometimes|required|in:oz,lbs,g,kg,tonnes',
            'physicalDimensions.lengthUnit' => 'sometimes|required|in:in,cm',
            'physicalDimensions.thousandsToken' => 'sometimes|required|string|size:1',
            'physicalDimensions.decimalToken' => 'sometimes|required|string|size:1',
            'physicalDimensions.decimalPlaces' => 'sometimes|required|integer|between:0,4',
            'physicalDimensions.factoringDimension' => 'sometimes|required|in:product_depth,product_width,product_height',

            'dateTimezone' => 'sometimes|array:timezone,dstEnabled,dateFormat,extendedDateTimeFormat,customDateFormat,customExtendedDateTimeFormat,'
                . 'dropdownOptions,timezoneLabel,timezoneSelection,dateFormatId,extendedDateTimeFormatId,dateFormatSelection,extendedDateTimeFormatSelection',
            'dateTimezone.timezone' => 'sometimes|required|timezone',
            'dateTimezone.dstEnabled' => 'sometimes|required|boolean',
            // A format identifier (dropdownOptions value), "custom", or -
            // for older clients - a PHP date format string.
            'dateTimezone.dateFormat' => 'sometimes|required|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
            'dateTimezone.dateFormatId' => 'sometimes|required|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
            'dateTimezone.extendedDateTimeFormat' => 'sometimes|required|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
            'dateTimezone.extendedDateTimeFormatId' => 'sometimes|required|string|max:' . LocalizationOptions::EXTENDED_FORMAT_MAX,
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
            $current = $this->localizationService->getSettings();

            // Country: merge the sent fields into the saved ones.
            $country = $current->country ?? [];
            $countryInput = $input['country'] ?? [];
            if (array_key_exists('defaultCountry', $countryInput)) {
                $country['default_country'] = $countryInput['defaultCountry'];
            }
            if (array_key_exists('countryCode', $countryInput)) {
                $country['country_code'] = strtoupper($countryInput['countryCode']);
            }

            // Physical dimensions: explicit camelCase => column mapping.
            $physical = $current->physical_dimensions ?? [];
            $physicalInput = $input['physicalDimensions'] ?? [];
            $physicalMap = [
                'weightUnit' => 'weight_unit',
                'lengthUnit' => 'length_unit',
                'thousandsToken' => 'thousands_token',
                'decimalToken' => 'decimal_token',
                'decimalPlaces' => 'decimal_places',
                'factoringDimension' => 'factoring_dimension',
            ];
            foreach ($physicalMap as $field => $column) {
                if (array_key_exists($field, $physicalInput)) {
                    $physical[$column] = $field === 'decimalPlaces'
                        ? (int) $physicalInput[$field]
                        : $physicalInput[$field];
                }
            }
            if (($physical['decimal_token'] ?? null) !== null
                && ($physical['decimal_token'] ?? null) === ($physical['thousands_token'] ?? null)) {
                $field = array_key_exists('decimalToken', $physicalInput) ? 'decimalToken' : 'thousandsToken';

                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => ["physicalDimensions.{$field}" => ['The decimal token and thousands token must be different.']],
                ], 422);
            }

            // Date and timezone: only the sent fields change. date_format /
            // extended_date_time_format stay the PHP formats every reader
            // uses; the selection and the custom formats are stored next
            // to them.
            $dateTimezone = $current->date_timezone ?? [];
            $dateInput = $input['dateTimezone'] ?? [];
            if (array_key_exists('timezone', $dateInput)) {
                $dateTimezone['timezone'] = $dateInput['timezone'];
            }
            if (array_key_exists('dstEnabled', $dateInput)) {
                $dateTimezone['dst_enabled'] = (bool) $dateInput['dstEnabled'];
            }

            $formatErrors = [];
            foreach (['date', 'extended'] as $kind) {
                $resolved = $this->resolveFormatInput($kind, $dateInput, $current->date_timezone ?? []);
                if ($resolved === null) {
                    continue; // nothing sent for this format
                }
                if ($resolved['error'] !== null) {
                    $formatErrors['dateTimezone.' . $resolved['error']['field']] = [$resolved['error']['message']];

                    continue;
                }
                [$formatKey, $idKey, $customKey] = LocalizationOptions::keys($kind);
                $dateTimezone[$formatKey] = $resolved['format'];
                $dateTimezone[$idKey] = $resolved['id'];
                $dateTimezone[$customKey] = $resolved['customFormat'];
            }
            if ($formatErrors !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $formatErrors,
                ], 422);
            }

            $settings = $this->localizationService->updateAllSettings([
                'country' => $country,
                'physical_dimensions' => $physical,
                'date_timezone' => $dateTimezone,
            ]);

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
     * Resolve the date ('date') or extended date/time ('extended') format
     * from the sent fields, or null when none of them was sent.
     *
     * The selection comes from the *FormatId field, or from the *Format
     * field (identifier, "custom" or a PHP format). When a client sends
     * back both and only one of them differs from the saved selection,
     * that one is the change. When only the custom format is sent, the
     * saved selection is kept. An invalid custom format only fails while
     * "custom" is the selection; otherwise it is ignored.
     */
    private function resolveFormatInput(string $kind, array $input, array $stored): ?array
    {
        [$formatField, $idField, $customField] = $kind === 'extended'
            ? ['extendedDateTimeFormat', 'extendedDateTimeFormatId', 'customExtendedDateTimeFormat']
            : ['dateFormat', 'dateFormatId', 'customDateFormat'];

        $selectedId = isset($input[$idField]) ? (string) $input[$idField] : null;
        $selectedFormat = isset($input[$formatField]) ? (string) $input[$formatField] : null;
        $customSent = array_key_exists($customField, $input);
        if ($selectedId === null && $selectedFormat === null && !$customSent) {
            return null;
        }

        $currentSelection = LocalizationOptions::selection($kind, $stored);
        $isCurrent = fn (string $value) => in_array($value, [$currentSelection['id'], $currentSelection['format']], true)
            || LocalizationOptions::valueForLabel($kind, $value) === $currentSelection['id'];

        if ($selectedId !== null && $selectedFormat !== null) {
            $selected = (!$isCurrent($selectedFormat) && $isCurrent($selectedId)) ? $selectedFormat : $selectedId;
        } else {
            $selected = $selectedId ?? $selectedFormat ?? $currentSelection['id'];
        }

        $custom = $input[$customField] ?? null;
        $value = (string) LocalizationOptions::valueForLabel($kind, $selected);
        $catalog = LocalizationOptions::catalog($kind);
        $isPredefined = isset($catalog[$value]) || in_array($value, $catalog, true);
        if ($isPredefined && is_string($custom) && trim($custom) !== '') {
            $max = $kind === 'extended' ? LocalizationOptions::EXTENDED_FORMAT_MAX : LocalizationOptions::DATE_FORMAT_MAX;
            if (LocalizationOptions::customFormatError($custom, $max) !== null
                || LocalizationOptions::valueForLabel($kind, $custom) !== $custom) {
                $custom = null; // keep the saved custom format
            }
        }

        return LocalizationOptions::resolveInput($kind, $selected, $custom, $stored);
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
