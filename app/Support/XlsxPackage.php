<?php

namespace App\Support;

use RuntimeException;
use SimpleXMLElement;
use XMLReader;
use ZipArchive;

/**
 * Finds the parts of an .xlsx package without reading the sheets: the
 * worksheets in workbook order (with their names) and the shared strings,
 * resolved through the package relationships as PhpSpreadsheet resolves
 * them. Chart sheets are left out: they have no rows.
 */
final class XlsxPackage
{
    /**
     * @return array{sheets: list<array{name: string, entry: string}>, sharedStrings: ?string}
     */
    public static function parts(ZipArchive $zip): array
    {
        $workbookPath = null;
        foreach (self::relationships($zip, '_rels/.rels') as $relation) {
            if (str_ends_with($relation['type'], '/officeDocument')) {
                $workbookPath = self::resolveTarget('', $relation['target']);
                break;
            }
        }
        $workbookPath ??= 'xl/workbook.xml';
        $workbookDir = str_contains($workbookPath, '/') ? substr($workbookPath, 0, strrpos($workbookPath, '/')) : '';

        $worksheets = [];
        $sharedStrings = null;
        $relsPath = ($workbookDir === '' ? '' : $workbookDir . '/') . '_rels/' . basename($workbookPath) . '.rels';
        foreach (self::relationships($zip, $relsPath) as $relation) {
            if (str_ends_with($relation['type'], '/worksheet')) {
                $worksheets[$relation['id']] = self::resolveTarget($workbookDir, $relation['target']);
            } elseif (str_ends_with($relation['type'], '/sharedStrings')) {
                $sharedStrings = self::entryName($zip, self::resolveTarget($workbookDir, $relation['target']));
            }
        }

        $sheets = [];
        foreach (self::xml($zip, $workbookPath)->xpath('//*[local-name()="sheets"]/*[local-name()="sheet"]') ?: [] as $sheet) {
            $relationId = null;
            foreach ($sheet->getNamespaces(true) as $namespace) {
                if (str_contains($namespace, 'relationships') && isset($sheet->attributes($namespace)['id'])) {
                    $relationId = (string) $sheet->attributes($namespace)['id'];
                }
            }
            $entry = $relationId !== null && isset($worksheets[$relationId])
                ? self::entryName($zip, $worksheets[$relationId])
                : null;
            if ($entry !== null) {
                $sheets[] = ['name' => (string) $sheet['name'], 'entry' => $entry];
            }
        }

        return ['sheets' => $sheets, 'sharedStrings' => $sharedStrings];
    }

    /** The entry's real name (generators differ in case), or null. */
    public static function entryName(ZipArchive $zip, string $path): ?string
    {
        $index = $zip->locateName($path, ZipArchive::FL_NOCASE);

        return $index === false ? null : $zip->getNameIndex($index);
    }

    /** Streams one entry of the package. */
    public static function open(string $path, string $entry): XMLReader
    {
        $xml = new XMLReader();
        if (!@$xml->open('zip://' . $path . '#' . $entry, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException('Unable to read the spreadsheet.');
        }

        return $xml;
    }

    /** @return list<array{id: string, type: string, target: string}> */
    private static function relationships(ZipArchive $zip, string $path): array
    {
        if (self::entryName($zip, $path) === null) {
            return [];
        }

        $relations = [];
        foreach (self::xml($zip, $path)->xpath('//*[local-name()="Relationship"]') ?: [] as $relation) {
            $relations[] = [
                'id'     => (string) $relation['Id'],
                'type'   => (string) $relation['Type'],
                'target' => (string) $relation['Target'],
            ];
        }

        return $relations;
    }

    private static function resolveTarget(string $baseDir, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }

        $parts = [];
        foreach (explode('/', ($baseDir === '' ? '' : $baseDir . '/') . $target) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.' && $part !== '') {
                $parts[] = $part;
            }
        }

        return implode('/', $parts);
    }

    /** Small package parts only (relationships, workbook). */
    private static function xml(ZipArchive $zip, string $path): SimpleXMLElement
    {
        $name = self::entryName($zip, $path);
        $xml = $name !== null ? $zip->getFromName($name) : false;
        $document = $xml !== false ? simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET) : false;
        if ($document === false) {
            throw new RuntimeException('Unable to read the workbook structure.');
        }

        return $document;
    }
}
