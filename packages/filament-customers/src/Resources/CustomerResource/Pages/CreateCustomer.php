<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources\CustomerResource\Pages;

use AIArmada\Customers\Features\Identity\Api\IdentityApi;
use AIArmada\FilamentCustomers\Resources\CustomerResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateCustomer extends CreateRecord
{
    protected static string $resource = CustomerResource::class;

    /** @param array<string, mixed> $data */
    protected function handleRecordCreation(array $data): Model
    {
        $customer = app(IdentityApi::class)->createCustomer($data);
        $model = static::getResource()::getModel();

        return $model::query()->findOrFail($customer->id);
    }
}
