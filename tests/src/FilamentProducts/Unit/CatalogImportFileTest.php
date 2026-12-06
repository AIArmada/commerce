<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentProducts\Actions\DeleteCatalogImportFile;
use Illuminate\Support\Facades\Storage;

uses(FilamentTestCase::class);

it('rejects ambiguous import paths without deleting files', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('imports/catalog.csv', 'sku,name');

    expect(fn () => app(DeleteCatalogImportFile::class)->execute("imports/catalog.csv\n"))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(DeleteCatalogImportFile::class)->execute('imports/../catalog.csv'))->toThrow(InvalidArgumentException::class);

    Storage::disk('local')->assertExists('imports/catalog.csv');
    app(DeleteCatalogImportFile::class)->execute('imports/catalog.csv');
    Storage::disk('local')->assertMissing('imports/catalog.csv');
});
