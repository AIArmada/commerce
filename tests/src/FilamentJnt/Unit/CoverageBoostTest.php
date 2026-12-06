<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentJnt\FilamentJntTestCase;
use AIArmada\FilamentJnt\Resources\JntOrderResource;
use AIArmada\FilamentJnt\Resources\JntOrderResource\Pages\ListJntOrders;
use AIArmada\FilamentJnt\Resources\JntOrderResource\Pages\ViewJntOrder;
use AIArmada\FilamentJnt\Resources\JntTrackingEventResource;
use AIArmada\FilamentJnt\Resources\JntTrackingEventResource\Pages\ListJntTrackingEvents;
use AIArmada\FilamentJnt\Resources\JntTrackingEventResource\Pages\ViewJntTrackingEvent;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource\Pages\ListJntWebhookLogs;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource\Pages\ViewJntWebhookLog;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrderItem;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\TranslatableContentDriver;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Component as LivewireComponent;

uses(FilamentJntTestCase::class);

afterEach(function (): void {
    Mockery::close();
});

if (! function_exists('filamentJnt_makeSchemaLivewire')) {
    function filamentJnt_makeSchemaLivewire(): LivewireComponent & HasSchemas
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

            public function getSchemaComponent(
                string $key,
                bool $withHidden = false,
                array $skipComponentsChildContainersWhileSearching = [],
            ): Component | Action | ActionGroup | null {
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

function makeFilamentJntTable(): Table
{
    /** @var HasTable $livewire */
    $livewire = Mockery::mock(HasTable::class);

    return Table::make($livewire);
}

it('builds Filament JNT resources, schemas, tables and read-only pages', function (): void {
    $schemaLivewire = filamentJnt_makeSchemaLivewire();

    foreach ([
        JntOrderResource::class,
        JntTrackingEventResource::class,
        JntWebhookLogResource::class,
    ] as $resource) {
        expect($resource::table(makeFilamentJntTable()))->toBeInstanceOf(Table::class);
        expect($resource::infolist(Schema::make($schemaLivewire)))->toBeInstanceOf(Schema::class);
        expect($resource::getPages())->toBeArray();
        expect($resource::getGloballySearchableAttributes())->toBeArray();
        expect($resource::getNavigationBadgeColor())->toBeString();
        expect($resource::getNavigationBadge())->toBeNull();
    }

    foreach ([ListJntOrders::class, ListJntTrackingEvents::class, ListJntWebhookLogs::class] as $pageClass) {
        $page = app($pageClass);

        expect($page->getTitle())->toBeString();
        expect($page->getSubheading())->toBeString();

        $method = new ReflectionMethod($pageClass, 'getHeaderActions');

        expect($method->invoke($page))->toBe([]);
    }

    foreach ([ViewJntOrder::class, ViewJntTrackingEvent::class, ViewJntWebhookLog::class] as $pageClass) {
        $page = app($pageClass);

        $method = new ReflectionMethod($pageClass, 'getHeaderActions');

        expect($method->invoke($page))->toBeArray();
    }
});

it('caps actual infolist tracking events and items using configuration', function (): void {
    config()->set('jnt.owner.enabled', false);
    config()->set('filament-jnt.infolist.tracking_events_limit', 2);
    config()->set('filament-jnt.infolist.items_limit', 1);

    $order = JntOrder::query()->create([
        'order_id' => 'ORD-INFOLIST-1',
        'customer_code' => 'CUST',
    ]);

    foreach (range(1, 5) as $index) {
        JntTrackingEvent::query()->create([
            'order_id' => $order->id,
            'tracking_number' => 'TRK-INFOLIST-1',
            'scan_type_code' => '20',
            'scan_time' => now()->addMinutes($index),
        ]);
    }

    foreach (range(1, 3) as $index) {
        JntOrderItem::query()->create([
            'order_id' => $order->id,
            'name' => 'Item ' . $index,
            'quantity' => 1,
            'weight_grams' => 100,
            'unit_price_minor' => 100,
            'currency' => 'MYR',
        ]);
    }

    $schema = JntOrderResource::infolist(Schema::make(filamentJnt_makeSchemaLivewire())->record($order));
    $components = collect($schema->getFlatComponents());
    $tracking = $components->first(fn (Component $component): bool => $component instanceof RepeatableEntry && $component->getName() === 'trackingEvents');
    $items = $components->first(fn (Component $component): bool => $component instanceof RepeatableEntry && $component->getName() === 'items');

    expect($tracking)->toBeInstanceOf(RepeatableEntry::class)
        ->and($items)->toBeInstanceOf(RepeatableEntry::class);

    expect($tracking->getState())->toHaveCount(2)
        ->and($items->getState())->toHaveCount(1)
        ->and(JntTrackingEvent::query()->where('order_id', $order->id)->count())->toBe(5)
        ->and($order->items()->count())->toBe(3);
});
