<?php

namespace App\Support;

/**
 * Size, row and column limits for spreadsheet imports (config/imports.php),
 * checked before any heavy work, with messages that say what to do.
 */
final class ImportLimits
{
    private function __construct(
        public readonly string $label,
        public readonly int $maxFileSizeKb,
        public readonly int $maxRows,
        public readonly int $maxColumns,
    ) {
    }

    public static function for(string $import): self
    {
        $config = config('imports.' . $import, []);

        return new self(
            match ($import) {
                'products'  => 'Product',
                'customers' => 'Customer',
                'tracking'  => 'Tracking number',
                default     => ucfirst($import),
            },
            max(1, (int) ($config['maxFileSizeKb'] ?? 20480)),
            max(1, (int) ($config['maxRows'] ?? 25000)),
            max(1, (int) ($config['maxColumns'] ?? 120)),
        );
    }

    /** Validation rule for the uploaded file's size, in kilobytes. */
    public function fileSizeRule(): string
    {
        return 'max:' . $this->maxFileSizeKb;
    }

    public function fileSizeMessage(): string
    {
        return $this->label . ' import files can be at most ' . self::size($this->maxFileSizeKb) . '.';
    }

    /** Null when the upload is within the size limit. */
    public function fileSizeError(int $bytes): ?string
    {
        return $bytes > $this->maxFileSizeKb * 1024 ? $this->fileSizeMessage() : null;
    }

    /**
     * Null when the dimensions are within the limits.
     *
     * @param  array{rows: int, columns: int}  $dimensions  from ImportRowCounter::inspect()
     */
    public function dimensionsError(array $dimensions): ?string
    {
        if ($dimensions['rows'] > $this->maxRows) {
            return sprintf(
                'The file has %s rows. %s imports can take at most %s rows per file: split it into smaller files and import them one after another.',
                number_format($dimensions['rows']),
                $this->label,
                number_format($this->maxRows)
            );
        }

        if ($dimensions['columns'] > $this->maxColumns) {
            return sprintf(
                'The file has %s columns. %s imports can take at most %s columns: remove the columns you do not need.',
                number_format($dimensions['columns']),
                $this->label,
                number_format($this->maxColumns)
            );
        }

        return null;
    }

    private static function size(int $kilobytes): string
    {
        return $kilobytes % 1024 === 0
            ? ($kilobytes / 1024) . ' MB'
            : number_format($kilobytes) . ' KB';
    }
}
