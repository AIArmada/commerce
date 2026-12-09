<?php

declare(strict_types=1);

namespace AIArmada\Addressing\Features\ReferenceIntegrity;

use AIArmada\Addressing\Features\ReferenceIntegrity\Actions\CompareAddressingReferenceExportsAction;
use AIArmada\Addressing\Features\ReferenceIntegrity\Actions\DiffCldrSubdivisionsAction;
use AIArmada\Addressing\Features\ReferenceIntegrity\Actions\DiffGoogleAddressReferenceAction;
use AIArmada\Addressing\Features\ReferenceIntegrity\Actions\ExportAddressingReferencesAction;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\CompareAddressingReferenceExportsCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\DiffCldrSubdivisionsCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\DiffGoogleAddressReferenceCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\EntryPoints\Commands\ExportAddressingReferencesCommand;
use AIArmada\Addressing\Features\ReferenceIntegrity\Support\ReferenceExportFile;
use AIArmada\Addressing\Features\ReferenceIntegrity\Support\ReferenceExportSorter;
use AIArmada\Addressing\Platform\FeatureModule as FeatureModuleContract;
use Illuminate\Console\Application as Artisan;
use Illuminate\Contracts\Foundation\Application;

final class FeatureModule implements FeatureModuleContract
{
    public function register(Application $app): void
    {

        foreach ([
            DiffCldrSubdivisionsAction::class,
            DiffGoogleAddressReferenceAction::class,
            ReferenceExportFile::class,
            ReferenceExportSorter::class,
            CompareAddressingReferenceExportsAction::class,
            ExportAddressingReferencesAction::class,
        ] as $class) {
            $app->singleton($class);
        }
    }

    public function boot(Application $app): void
    {
        Artisan::starting(static function (Artisan $artisan): void {
            $artisan->resolveCommands([
                CompareAddressingReferenceExportsCommand::class,
                DiffCldrSubdivisionsCommand::class,
                DiffGoogleAddressReferenceCommand::class,
                ExportAddressingReferencesCommand::class,
            ]);
        });
    }
}
