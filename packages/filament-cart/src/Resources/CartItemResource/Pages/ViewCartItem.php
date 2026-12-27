<?php

declare(strict_types=1);

namespace AIArmada\FilamentCart\Resources\CartItemResource\Pages;

use AIArmada\Cart\Features\Snapshots\Models\CartSnapshot;
use AIArmada\Cart\Features\Snapshots\Models\CartSnapshotItem;
use AIArmada\FilamentCart\Resources\CartItemResource;
use Filament\Resources\Pages\ViewRecord;

final class ViewCartItem extends ViewRecord
{
    protected static string $resource = CartItemResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->getRecord();

        if (! $record instanceof CartSnapshotItem) {
            return $data;
        }

        $cart = $record->getRelationValue('cart');
        $identifier = $cart instanceof CartSnapshot ? $cart->identifier : null;
        $instance = $cart instanceof CartSnapshot ? $cart->instance : null;

        $data['subtotal'] = $record->getAttribute('subtotal');
        $data['cart'] = ['identifier' => $identifier];
        $data['instance'] = $instance;
        $data['identifier'] = $identifier;

        return $data;
    }
}
