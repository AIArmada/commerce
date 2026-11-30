<?php

declare(strict_types=1);

namespace AIArmada\Docs\Support;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class DocRichContentStorage
{
    public static function directory(): string
    {
        $directory = self::configuredDirectory();

        if (! OwnerScopeConfigFactory::fromConfig('docs.owner')->enabled) {
            return $directory;
        }

        $owner = OwnerContext::resolve();

        OwnerContext::assertResolvedOrExplicitGlobal(
            $owner,
            'Document rich-content attachments require an owner context.',
        );

        return OwnerFilesystem::path($owner, $directory);
    }

    public static function isAllowedFileId(mixed $file): bool
    {
        if (! is_string($file) || $file === '') {
            return false;
        }

        if (str_contains($file, '\\') || str_contains($file, '..') || str_starts_with($file, '/') || preg_match('/[\x00-\x1f\x7f]/', $file) === 1) {
            return false;
        }

        $directory = self::directory();

        $prefix = $directory . '/';

        return Str::startsWith($file, $prefix) && mb_strlen($file) > mb_strlen($prefix) && ! str_ends_with($file, '/');
    }

    private static function configuredDirectory(): string
    {
        $directory = mb_trim((string) config('docs.storage.rich_content_path', 'docs/rich-content'), '/');
        $directory = str_replace('\\', '/', $directory);

        if (str_contains($directory, '..')) {
            throw new InvalidArgumentException('Document rich-content directory cannot contain traversal segments.');
        }

        return $directory === '' ? 'docs/rich-content' : $directory;
    }
}
