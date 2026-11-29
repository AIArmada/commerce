<?php

declare(strict_types=1);

namespace AIArmada\Docs\Support;

use Illuminate\Support\Str;
use InvalidArgumentException;

final class DocPdfPath
{
    public static function forDocument(string $docType, string $docId, ?string $fingerprint = null): string
    {
        if (! Str::isUuid($docId)) {
            throw new InvalidArgumentException('A persisted document UUID is required.');
        }

        $base = self::basePath($docType);

        if ($fingerprint === null) {
            $filename = $docId . '.pdf';

            return $base === '' ? $filename : "{$base}/{$filename}";
        }

        if (preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1) {
            throw new InvalidArgumentException('A document PDF fingerprint must be a lowercase SHA-256 hash.');
        }

        $path = $docId . '/' . $fingerprint . '.pdf';

        return $base === '' ? $path : "{$base}/{$path}";
    }

    public static function directoryForDocument(string $docType, string $docId): string
    {
        if (! Str::isUuid($docId)) {
            throw new InvalidArgumentException('A persisted document UUID is required.');
        }

        $base = self::basePath($docType);

        return $base === '' ? $docId : "{$base}/{$docId}";
    }

    public static function belongsToDocument(string $docType, string $docId, string $path): bool
    {
        return $path === self::forDocument($docType, $docId)
            || str_starts_with($path, self::directoryForDocument($docType, $docId) . '/');
    }

    private static function basePath(string $docType): string
    {
        $key = DocTypeKey::sanitize($docType);
        $path = $key === null ? null : config("docs.types.{$key}.storage.path");

        return mb_trim(is_string($path) && $path !== '' ? $path : (string) config('docs.storage.path', 'docs'), '/');
    }

    public static function filename(string $docNumber, ?string $docType = null): string
    {
        $label = $docType === null ? $docNumber : ucfirst(str_replace('_', '-', $docType)) . '-' . $docNumber;
        $base = preg_replace('/[^A-Za-z0-9_-]+/', '-', $label) ?? '';
        $base = mb_trim(mb_substr(mb_trim($base, '-_'), 0, 150), '-_');

        return ($base === '' ? 'document' : $base) . '.pdf';
    }

    public static function diskForType(string $docType): string
    {
        $key = DocTypeKey::sanitize($docType);

        if ($key !== null) {
            $disk = config("docs.types.{$key}.storage.disk");

            if (is_string($disk) && $disk !== '') {
                return $disk;
            }
        }

        return config('docs.storage.disk', 'local');
    }
}
