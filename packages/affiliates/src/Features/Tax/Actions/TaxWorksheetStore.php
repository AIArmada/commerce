<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Tax\Actions;

use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

final readonly class TaxWorksheetStore
{
    public function store(string $path, string $content): void
    {
        if (! Storage::disk('affiliate-tax-documents')->put($path, $content, 'private')) {
            throw new RuntimeException('Tax worksheet could not be stored.');
        }
    }

    public function delete(string $path): void
    {
        if (! preg_match('~\A(?:tax-documents/)([0-9]{4})/1099-NEC-\1-[0-9a-fA-F-]{36}-[0-9a-fA-F-]{36}\.pdf\z~D', $path)) {
            throw new InvalidArgumentException('Invalid tax worksheet storage path.');
        }

        if (! Storage::disk('affiliate-tax-documents')->delete($path) && Storage::disk('affiliate-tax-documents')->exists($path)) {
            throw new RuntimeException('Tax worksheet could not be deleted.');
        }
    }
}
