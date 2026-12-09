<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\Geography\EntryPoints\Commands\ImportAddressAreasCommand;
use AIArmada\Addressing\Features\Geography\EntryPoints\Commands\SeedCountryGeographiesCommand;
use AIArmada\Addressing\Features\PostalCodes\EntryPoints\Commands\SeedPostalCodesCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\CompareAddressingReferenceExportsCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\DiffCldrSubdivisionsCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\DiffGoogleAddressReferenceCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\ExportAddressingReferencesCommand;
use AIArmada\Addressing\Features\ResolutionGaps\EntryPoints\Commands\ExportResolutionGapAliasesCommand;
use AIArmada\Addressing\Features\ResolutionGaps\EntryPoints\Commands\ReportResolutionGapsCommand;
use Illuminate\Support\Facades\Artisan;

it('registers all addressing commands from their owning features', function (): void {
    $registered = Artisan::all();

    foreach ([
        'address:import-areas' => ImportAddressAreasCommand::class,
        'address:seed-geographies' => SeedCountryGeographiesCommand::class,
        'address:seed-postal-codes' => SeedPostalCodesCommand::class,
        'address:reference:compare' => CompareAddressingReferenceExportsCommand::class,
        'address:reference:cldr' => DiffCldrSubdivisionsCommand::class,
        'address:reference:google' => DiffGoogleAddressReferenceCommand::class,
        'address:reference:export' => ExportAddressingReferencesCommand::class,
        'address:export-gap-aliases' => ExportResolutionGapAliasesCommand::class,
        'address:resolution-gaps' => ReportResolutionGapsCommand::class,
    ] as $name => $command) {
        expect($registered[$name] ?? null)->toBeInstanceOf($command);
    }
});
