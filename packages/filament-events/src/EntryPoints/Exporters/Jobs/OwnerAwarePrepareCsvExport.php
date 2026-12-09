<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Exporters\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use AIArmada\FilamentEvents\Support\OwnerContextOptions;
use Filament\Actions\Exports\Jobs\PrepareCsvExport;

final class OwnerAwarePrepareCsvExport extends PrepareCsvExport implements OwnerScopedJob
{
    use OwnerContextJob;

    public function ownerContext(): OwnerJobContext
    {
        return OwnerContextOptions::fromOptions($this->options);
    }

    public function getExportCsvJob(): string
    {
        return OwnerAwareExportCsv::class;
    }

    protected function performJob(): void
    {
        parent::handle();
    }
}
