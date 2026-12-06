<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentShipping\Resources\ReturnAuthorizationResource;
use AIArmada\FilamentShipping\Resources\ShipmentResource;
use AIArmada\FilamentShipping\Resources\ShipmentResource\RelationManagers\EventsRelationManager;
use AIArmada\FilamentShipping\Resources\ShipmentResource\RelationManagers\ItemsRelationManager;
use AIArmada\FilamentShipping\Resources\ShippingRateResource;
use AIArmada\FilamentShipping\Resources\ShippingZoneResource;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\TranslatableContentDriver;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Component as LivewireComponent;

if (! function_exists('filamentShipping_makeSchemaLivewire')) {
    function filamentShipping_makeSchemaLivewire(): LivewireComponent & HasSchemas
    {
        return new class extends LivewireComponent implements HasSchemas
        {
            public function makeFilamentTranslatableContentDriver(): ?TranslatableContentDriver
            {
                return null;
            }

            public function getOldSchemaState(string $statePath): mixed
            {
                return null;
            }

            public function getSchemaComponent(string $key, bool $withHidden = false, array $skipComponentsChildContainersWhileSearching = []): Component | Action | ActionGroup | null
            {
                return null;
            }

            public function getSchema(string $name): ?Schema
            {
                return null;
            }

            public function currentlyValidatingSchema(?Schema $schema): void {}

            public function getDefaultTestingSchemaName(): ?string
            {
                return null;
            }
        };
    }
}

uses(FilamentTestCase::class);

it('exposes the shipping rate administration surface', function (): void {
    $schema = ShippingRateResource::form(Schema::make(filamentShipping_makeSchemaLivewire()));
    $table = ShippingRateResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('zone.name', 'name', 'method_code', 'carrier_code', 'calculation_type', 'base_rate', 'delivery_estimate', 'active')
        ->and($table->getRecordActions())->not->toBeEmpty()
        ->and(ShippingRateResource::getPages())->toHaveKeys(['index', 'create', 'edit']);
});

it('exposes the shipping zone administration surface', function (): void {
    $schema = ShippingZoneResource::form(Schema::make(filamentShipping_makeSchemaLivewire()));
    $table = ShippingZoneResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('name', 'code', 'type', 'priority', 'is_default', 'active', 'rates_count')
        ->and($table->getRecordActions())->not->toBeEmpty()
        ->and(ShippingZoneResource::getPages())->toHaveKeys(['index', 'create', 'edit']);
});

it('exposes the shipment administration surface and relation managers', function (): void {
    $schema = ShipmentResource::form(Schema::make());
    $table = ShipmentResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('reference', 'carrier_code', 'tracking_number', 'status', 'total_weight', 'shipping_cost', 'shipped_at', 'created_at')
        ->and($table->getRecordActions())->not->toBeEmpty()
        ->and(ShipmentResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit'])
        ->and(ShipmentResource::getRelations())->toBe([ItemsRelationManager::class, EventsRelationManager::class]);
});

it('exposes the return authorization administration surface', function (): void {
    $schema = ReturnAuthorizationResource::form(Schema::make());
    $table = ReturnAuthorizationResource::table(Table::make(Mockery::mock(HasTable::class)));

    expect($schema->getComponents())->not->toBeEmpty()
        ->and(array_keys($table->getColumns()))->toContain('rma_number', 'order_reference', 'status', 'type', 'reason', 'items_count', 'created_at')
        ->and($table->getRecordActions())->not->toBeEmpty()
        ->and(ReturnAuthorizationResource::getPages())->toHaveKeys(['index', 'create', 'view', 'edit']);
});
