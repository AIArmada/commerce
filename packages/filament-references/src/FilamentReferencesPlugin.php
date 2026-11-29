<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences;

use AIArmada\FilamentReferences\Resources\ReferenceResource;
use Filament\Contracts\Plugin;
use Filament\Panel;

final class FilamentReferencesPlugin implements Plugin
{
    public static function make(): static
    {
        return app(self::class);
    }

    public function getId(): string
    {
        return 'filament-references';
    }

    public function register(Panel $panel): void
    {
        if (config('filament-references.resources.references.enabled', true)) {
            $panel->resources([ReferenceResource::class]);
        }
    }

    public function boot(Panel $panel): void {}
}
