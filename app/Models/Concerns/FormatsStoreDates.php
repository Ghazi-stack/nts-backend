<?php

namespace App\Models\Concerns;

use App\Services\StoreLocalization;
use Illuminate\Support\Str;

/**
 * Adds store-local, store-formatted copies of a model's date fields to its
 * JSON, next to the unchanged raw (UTC) values:
 *  - $storeLocalDateTimes: timestamps, e.g. created_at -> createdAtFormatted
 *    (store timezone, extended date and time format);
 *  - $storeLocalDates: calendar dates (DATE columns), e.g. date_shipped ->
 *    dateShippedFormatted (date format, never shifted).
 * Only fields present in the serialized model get a formatted copy. A
 * formatting problem never breaks serialization (the copy is null).
 */
trait FormatsStoreDates
{
    public function attributesToArray()
    {
        $attributes = parent::attributesToArray();
        $dateTimes = property_exists($this, 'storeLocalDateTimes') ? $this->storeLocalDateTimes : [];
        $dates = property_exists($this, 'storeLocalDates') ? $this->storeLocalDates : [];
        if ($dateTimes === [] && $dates === []) {
            return $attributes;
        }

        try {
            $localization = app(StoreLocalization::class);
            $storeId = $this->storeIdForDates();
        } catch (\Throwable) {
            return $attributes;
        }

        foreach (['dateTime' => $dateTimes, 'date' => $dates] as $type => $columns) {
            foreach ($columns as $column) {
                if (!array_key_exists($column, $attributes)) {
                    continue;
                }
                try {
                    $value = $this->getAttribute($column);
                    $formatted = $type === 'dateTime'
                        ? $localization->formatDateTime($value, $storeId)
                        : $localization->formatCalendarDate($value, $storeId);
                } catch (\Throwable) {
                    $formatted = null;
                }
                $attributes[Str::camel($column) . 'Formatted'] = $formatted;
            }
        }

        return $attributes;
    }

    private function storeIdForDates(): ?int
    {
        $storeId = $this->getAttribute('store_id') ?? current_store_id();

        return is_numeric($storeId) && (int) $storeId > 0 ? (int) $storeId : null;
    }
}
