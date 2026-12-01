<?php

declare(strict_types=1);

use AIArmada\FilamentCart\Resources\CartItemResource;
use AIArmada\FilamentCart\Resources\CartResource;
use AIArmada\FilamentCart\Resources\ConditionResource;
use Filament\Resources\Resource;

describe('Resources', function (): void {
    $resources = [
        CartItemResource::class,
        CartResource::class,
        ConditionResource::class,
    ];

    foreach ($resources as $resource) {
        it("has valid configuration for {$resource}", function () use ($resource): void {
            expect(is_subclass_of($resource, Resource::class))->toBeTrue();
            expect($resource::getModel())->not->toBeNull();
            expect($resource::getPages())->toBeArray();
            expect($resource::getRelations())->toBeArray();
        });
    }
});
