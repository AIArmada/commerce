<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Schemas\VoucherForm;
use AIArmada\FilamentVouchers\Support\OwnerTypeRegistry;
use Filament\Schemas\Schema;

uses(FilamentTestCase::class);

function voucherFormSectionHeadings(): array
{
    $schema = VoucherForm::configure(Schema::make());

    return collect($schema->getComponents())
        ->map(fn ($component): ?string => method_exists($component, 'getHeading') ? $component->getHeading() : null)
        ->filter()
        ->values()
        ->all();
}

it('shows the ownership section only when owner mode is enabled', function (): void {
    config()->set('vouchers.owner.enabled', false);

    expect(voucherFormSectionHeadings())->not->toContain('Ownership');

    config()->set('vouchers.owner.enabled', true);
    config()->set('filament-vouchers.owners', [
        ['model' => User::class, 'label' => 'User'],
    ]);

    app()->forgetInstance(OwnerTypeRegistry::class);

    expect(voucherFormSectionHeadings())->toContain('Ownership');
});
