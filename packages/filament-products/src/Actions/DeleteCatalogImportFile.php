<?php

declare(strict_types=1);

namespace AIArmada\FilamentProducts\Actions;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

final readonly class DeleteCatalogImportFile
{
    public function execute(string $path): void
    {
        if (preg_match('~^imports/[a-zA-Z0-9_-]+\\.csv$~iD', $path) !== 1) {
            throw new InvalidArgumentException('Invalid catalog import path.');
        }

        if (! Storage::disk('local')->delete($path)) {
            throw new RuntimeException('Catalog import file could not be deleted.');
        }
    }
}
