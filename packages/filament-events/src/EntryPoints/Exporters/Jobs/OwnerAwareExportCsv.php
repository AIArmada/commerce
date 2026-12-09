<?php

declare(strict_types=1);

namespace AIArmada\FilamentEvents\EntryPoints\Exporters\Jobs;

use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use AIArmada\FilamentEvents\Support\OwnerContextOptions;
use Filament\Actions\Exports\Jobs\ExportCsv;

final class OwnerAwareExportCsv extends ExportCsv implements OwnerScopedJob
{
    use OwnerContextJob;

    public function ownerContext(): OwnerJobContext
    {
        return OwnerContextOptions::fromOptions($this->options);
    }

    protected function performJob(): void
    {
        parent::handle();
    }
}
