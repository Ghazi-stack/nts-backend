<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/** S3 writes for assets owned by one store. */
class StoreScopedMedia
{
    public const DISK = 's3';

    public function putFile(UploadedFile $file, string $folder, int $legacyStoreId, ?int $recordId = null): string
    {
        $key = $this->key($folder, $legacyStoreId, $recordId, $this->fileName($file));
        $stored = Storage::disk(self::DISK)->putFileAs(dirname($key), $file, basename($key));
        if (!is_string($stored) || $stored !== $key) {
            throw new RuntimeException('The file could not be stored.');
        }

        return $stored;
    }

    public function put(string $contents, string $folder, int $legacyStoreId, ?int $recordId, string $fileName, array $options = []): string
    {
        $key = $this->key($folder, $legacyStoreId, $recordId, $fileName);
        if (!Storage::disk(self::DISK)->put($key, $contents, $options)) {
            throw new RuntimeException('The file could not be stored.');
        }

        return $key;
    }

    public function url(string $key): string
    {
        return Storage::disk(self::DISK)->url($key);
    }

    /** Only new-format keys may be deleted automatically. Legacy root keys are ambiguous. */
    public function ownedKey(?string $stored, int $legacyStoreId): ?string
    {
        if (!$stored || $legacyStoreId < 1) {
            return null;
        }

        $path = rawurldecode((string) parse_url($stored, PHP_URL_PATH));
        $path = ltrim($path, '/');
        $pattern = '#(?:^|/)(' . preg_quote((string) $legacyStoreId, '#')
            . '/(?:brand_logos|category_images|logos|product_images|redirect_exports|carousel_images|blog_images|banner_images)/[A-Za-z0-9._/-]+)$#';

        return preg_match($pattern, $path, $matches) ? $matches[1] : null;
    }

    private function key(string $folder, int $legacyStoreId, ?int $recordId, string $fileName): string
    {
        if ($legacyStoreId < 1 || !preg_match('/^[a-z0-9_-]+$/i', $folder)) {
            throw new RuntimeException('A trusted legacy store ID and valid media folder are required.');
        }
        $parts = [(string) $legacyStoreId, $folder];
        if ($recordId !== null) {
            if ($recordId < 1) throw new RuntimeException('A valid media owner ID is required.');
            $parts[] = (string) $recordId;
        }
        $fileName = basename(str_replace('\\', '/', $fileName));
        if ($fileName === '' || $fileName === '.' || $fileName === '..') {
            throw new RuntimeException('A valid media file name is required.');
        }
        $parts[] = $fileName;
        return implode('/', $parts);
    }

    private function fileName(UploadedFile $file): string
    {
        return bin2hex(random_bytes(16)) . '.' . strtolower($file->guessExtension() ?: 'bin');
    }
}
