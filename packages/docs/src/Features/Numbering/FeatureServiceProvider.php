<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Numbering;

use AIArmada\Docs\Contracts\DocumentSequence;
use AIArmada\Docs\Contracts\DocumentSequenceSettings;
use AIArmada\Docs\Features\Numbering\Actions\ManageDocSequences;
use AIArmada\Docs\Features\Numbering\Actions\SequenceManager;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->singleton(SequenceManager::class);
        $app->bind(DocumentSequence::class, SequenceManager::class);
        $app->bind(DocumentSequenceSettings::class, ManageDocSequences::class);
    }
}
