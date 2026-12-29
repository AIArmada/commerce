<?php

declare(strict_types=1);

use AIArmada\Events\Data\EventFormat;
use AIArmada\FilamentEvents\Resources\EventResource;

test('event format exposes canonical options and labels', function (): void {
    expect(EventFormat::options())->toBe([
        'in_person' => 'In Person',
        'online' => 'Online',
        'hybrid' => 'Hybrid',
    ]);
});

test('filament event resource can be subclassed with custom navigation and extension hooks', function (): void {
    $subclass = new class extends EventResource
    {
        protected static function getTableColumns(): array
        {
            return parent::getTableColumns();
        }

        protected static function getDefaultRelationManagers(): array
        {
            return parent::getDefaultRelationManagers();
        }
    };

    expect($subclass::getRelations())->not->toBeEmpty();
});
