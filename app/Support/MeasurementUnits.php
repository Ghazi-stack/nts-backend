<?php

namespace App\Support;

/**
 * Weight and length units of the store's localization settings
 * (physical_dimensions.weight_unit / length_unit) and their conversion to
 * carrier units.
 *
 * Product weights (products.weight, products.dimensions.weight) and
 * dimensions are stored as the merchant entered them, in the store's
 * configured units: nothing converts them on save or import. They are
 * converted once, when a carrier request is built.
 */
class MeasurementUnits
{
    /** Pounds per unit, for the pound-based units. */
    private const POUND_UNITS = ['oz' => 1 / 16, 'lbs' => 1.0];

    /** Kilograms per unit, for the metric units. */
    private const KILOGRAM_UNITS = ['g' => 0.001, 'kg' => 1.0, 'tonnes' => 1000.0];

    /** Centimetres per inch (exact). */
    private const CM_PER_INCH = 2.54;

    /** Package label of each weight unit ("LB" as before for pounds). */
    private const WEIGHT_LABELS = ['oz' => 'OZ', 'lbs' => 'LB', 'g' => 'G', 'kg' => 'KG', 'tonnes' => 'TONNES'];

    /**
     * The localization weight unit (oz, lbs, g, kg, tonnes) for a setting
     * or a package label (OZ, LB, LBS, G, KG, TONNES); null when unknown.
     */
    public static function weightUnit(?string $unit): ?string
    {
        $unit = strtolower(trim((string) $unit));

        return match ($unit) {
            'oz', 'ounce', 'ounces' => 'oz',
            'lb', 'lbs', 'pound', 'pounds' => 'lbs',
            'g', 'gram', 'grams' => 'g',
            'kg', 'kgs', 'kilogram', 'kilograms' => 'kg',
            'tonne', 'tonnes', 't' => 'tonnes',
            default => null,
        };
    }

    /** The localization length unit (in, cm); null when unknown. */
    public static function lengthUnit(?string $unit): ?string
    {
        $unit = strtolower(trim((string) $unit));

        return match ($unit) {
            'in', 'inch', 'inches' => 'in',
            'cm', 'centimetre', 'centimetres', 'centimeter', 'centimeters' => 'cm',
            default => null,
        };
    }

    /** Upper-case package label of a weight unit (LB for pounds), or null. */
    public static function weightLabel(?string $unit): ?string
    {
        $unit = self::weightUnit($unit);

        return $unit === null ? null : self::WEIGHT_LABELS[$unit];
    }

    /** Upper-case package label of a length unit (IN, CM), or null. */
    public static function lengthLabel(?string $unit): ?string
    {
        $unit = self::lengthUnit($unit);

        return $unit === null ? null : strtoupper($unit);
    }

    /**
     * The carrier weight unit for a store unit, in the same measurement
     * system (no cross-system conversion): LB for oz and lbs, KG for g, kg
     * and tonnes. Null for an unknown unit.
     */
    public static function carrierWeightUnit(?string $unit): ?string
    {
        $unit = self::weightUnit($unit);
        if ($unit === null) {
            return null;
        }

        return isset(self::POUND_UNITS[$unit]) ? 'LB' : 'KG';
    }

    /**
     * A weight in the carrier unit (LB or KG), from the store unit.
     * Null for an unknown unit.
     */
    public static function toCarrierWeight(float $value, ?string $unit, int $precision = 4): ?float
    {
        $unit = self::weightUnit($unit);
        if ($unit === null) {
            return null;
        }

        $factor = self::POUND_UNITS[$unit] ?? self::KILOGRAM_UNITS[$unit];

        return round($value * $factor, $precision);
    }

    /** Kilograms per pound (exact, international avoirdupois pound). */
    private const KG_PER_POUND = 0.45359237;

    /**
     * A weight converted between localization units or package labels (oz,
     * lbs/LB, g, kg, tonnes), across systems when needed. Null for an
     * unknown unit.
     */
    public static function convertWeight(float $value, ?string $from, ?string $to, int $precision = 4): ?float
    {
        $from = self::weightUnit($from);
        $to = self::weightUnit($to);
        if ($from === null || $to === null) {
            return null;
        }
        if ($from === $to) {
            return round($value, $precision);
        }

        $kilograms = isset(self::POUND_UNITS[$from])
            ? $value * self::POUND_UNITS[$from] * self::KG_PER_POUND
            : $value * self::KILOGRAM_UNITS[$from];
        $converted = isset(self::POUND_UNITS[$to])
            ? $kilograms / self::KG_PER_POUND / self::POUND_UNITS[$to]
            : $kilograms / self::KILOGRAM_UNITS[$to];

        return round($converted, $precision);
    }

    /** A length converted between in and cm (IN/CM labels accepted). Null for an unknown unit. */
    public static function convertLength(float $value, ?string $from, ?string $to, int $precision = 4): ?float
    {
        $from = self::lengthUnit($from);
        $to = self::lengthUnit($to);
        if ($from === null || $to === null) {
            return null;
        }
        if ($from === $to) {
            return round($value, $precision);
        }

        return round($from === 'in' ? $value * self::CM_PER_INCH : $value / self::CM_PER_INCH, $precision);
    }
}
