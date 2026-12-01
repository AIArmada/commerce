<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherResource\Pages;

use AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\FilamentVouchers\Support\ConditionTargetFormData;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherCreator;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

final class CreateVoucher extends CreateRecord
{
    protected static string $resource = VoucherResource::class;

    protected function handleRecordCreation(array $data): Voucher
    {
        $voucher = app(VoucherCreator::class)->handle($data);

        return Voucher::query()->findOrFail($voucher->id);
    }

    protected function getRedirectUrl(): string
    {
        return self::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = parent::mutateFormDataBeforeCreate($data);

        $data = $this->enforceOwnerOnCreate($data);

        return $this->persistConditionTargetDefinition($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function enforceOwnerOnCreate(array $data): array
    {
        if (! OwnerScopeConfigFactory::fromConfig('vouchers.owner')->enabled) {
            return $data;
        }

        $owner = OwnerContext::resolve();

        if (! $owner instanceof Model) {
            if (! OwnerContext::isExplicitGlobal()) {
                throw new NoCurrentOwnerException(
                    'Creating vouchers requires an owner context or explicit global context.'
                );
            }

            $data['owner_type'] = null;
            $data['owner_id'] = null;

            return $data;
        }

        $data['owner_type'] = $owner->getMorphClass();
        $data['owner_id'] = (string) $owner->getKey();

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function persistConditionTargetDefinition(array $data): array
    {
        return ConditionTargetFormData::persist($data);
    }
}
