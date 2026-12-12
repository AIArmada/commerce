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
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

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

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                CompareAddressingReferenceExportsCommand::class,
                DiffCldrSubdivisionsCommand::class,
                DiffGoogleAddressReferenceCommand::class,
                ExportAddressingReferencesCommand::class,
            ]);
        }
    }
}
