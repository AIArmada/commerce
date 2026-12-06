<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\FilamentPricing\Resources\PriceListResource;
use AIArmada\FilamentPricing\Resources\PriceListResource\Pages\CreatePriceList;
use AIArmada\FilamentPricing\Resources\PriceListResource\Pages\EditPriceList;
use AIArmada\FilamentPricing\Resources\PriceListResource\Pages\ListPriceLists;
use AIArmada\FilamentPricing\Resources\PriceListResource\Pages\ViewPriceList;

uses(FilamentTestCase::class);

it('wires price list pages and their header actions to the correct resource', function (): void {
    expect(CreatePriceList::getResource())->toBe(PriceListResource::class);
    expect(ListPriceLists::getResource())->toBe(PriceListResource::class);
    expect(ViewPriceList::getResource())->toBe(PriceListResource::class);
    expect(EditPriceList::getResource())->toBe(PriceListResource::class);
    $list = new ListPriceLists;
    $view = new ViewPriceList;
    $edit = new EditPriceList;

    $getHeaderActions = static function (object $page): array {
        $method = new ReflectionMethod($page, 'getHeaderActions');

        /** @var array $actions */
        $actions = $method->invoke($page);

        return array_map(fn ($action): string => $action->getName(), $actions);
    };

    expect($getHeaderActions($list))->toBe(['create'])
        ->and($getHeaderActions($view))->toBe(['edit'])
        ->and($getHeaderActions($edit))->toBe(['view', 'delete']);
});
