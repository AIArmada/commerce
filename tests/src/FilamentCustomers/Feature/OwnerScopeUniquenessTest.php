<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Support\NullOwnerResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\FilamentCustomers\Resources\SegmentResource\Schemas\SegmentForm;
use AIArmada\FilamentShipping\Resources\ShippingZoneResource\Schemas\ShippingZoneForm;
use AIArmada\FilamentTax\Resources\TaxClassResource\Schemas\TaxClassForm;
use AIArmada\FilamentTax\Resources\TaxExemptionResource\Schemas\TaxExemptionForm;
use AIArmada\FilamentTax\Resources\TaxZoneResource\Schemas\TaxZoneForm;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxZone;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Contracts\TranslatableContentDriver;
use Illuminate\Validation\Rules\Unique;
use Livewire\Component as LivewireComponent;

if (! function_exists('ownerScopeUniquenessSchemaLivewire')) {
    function ownerScopeUniquenessSchemaLivewire(): LivewireComponent & HasSchemas
    {
        return new class extends LivewireComponent implements HasSchemas
        {
            use InteractsWithSchemas;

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

it('uses configured owner columns for form uniqueness', function (string $form, string $model, string $package, string $field): void {
    config()->set([
        $package . '.owner.enabled' => true,
        $package . '.owner.owner_type_column' => 'host_owner_type',
        $package . '.owner.owner_id_column' => 'host_owner_id',
    ]);

    $owner = User::factory()->create();

    OwnerContext::withOwner($owner, function () use ($owner, $form, $model, $field): void {
        $schema = $form::configure(Schema::make(ownerScopeUniquenessSchemaLivewire())->model($model));
        $input = collect($schema->getFlatComponents())->first(fn (Component $component): bool => $component instanceof TextInput && $component->getName() === $field);

        expect($input)->toBeInstanceOf(TextInput::class);

        $rule = collect($input->getValidationRules())->first(fn (mixed $rule): bool => $rule instanceof Unique);

        expect($rule)->toBeInstanceOf(Unique::class)
            ->and((string) $rule)->toContain(',host_owner_type,', ',host_owner_id,', $owner->getMorphClass(), (string) $owner->getKey());
    });
})->with([
    'customer segment' => [SegmentForm::class, Segment::class, 'customers', 'slug'],
    'shipping zone' => [ShippingZoneForm::class, ShippingZone::class, 'shipping', 'code'],
    'tax zone' => [TaxZoneForm::class, TaxZone::class, 'tax', 'code'],
    'tax class' => [TaxClassForm::class, TaxClass::class, 'tax', 'slug'],
    'tax exemption' => [TaxExemptionForm::class, TaxExemption::class, 'tax', 'certificate_number'],
]);

it('does not constrain uniqueness when model owner scoping is disabled', function (string $form, string $model, string $package, string $field): void {
    config()->set([
        'commerce-support.owner.enabled' => true,
        $package . '.owner.enabled' => false,
        $package . '.owner.owner_type_column' => 'host_owner_type',
        $package . '.owner.owner_id_column' => 'host_owner_id',
    ]);
    app()->instance(OwnerResolverInterface::class, new NullOwnerResolver);

    $schema = $form::configure(Schema::make(ownerScopeUniquenessSchemaLivewire())->model($model));
    $input = collect($schema->getFlatComponents())->first(fn (Component $component): bool => $component instanceof TextInput && $component->getName() === $field);

    expect($input)->toBeInstanceOf(TextInput::class);

    $rule = collect($input->getValidationRules())->first(fn (mixed $rule): bool => $rule instanceof Unique);

    expect($rule)->toBeInstanceOf(Unique::class)
        ->and((string) $rule)->not->toContain(',owner_type,', ',owner_id,', ',host_owner_type,', ',host_owner_id,');
})->with([
    'customer segment' => [SegmentForm::class, Segment::class, 'customers', 'slug'],
    'shipping zone' => [ShippingZoneForm::class, ShippingZone::class, 'shipping', 'code'],
    'tax zone' => [TaxZoneForm::class, TaxZone::class, 'tax', 'code'],
    'tax class' => [TaxClassForm::class, TaxClass::class, 'tax', 'slug'],
    'tax exemption' => [TaxExemptionForm::class, TaxExemption::class, 'tax', 'certificate_number'],
]);
