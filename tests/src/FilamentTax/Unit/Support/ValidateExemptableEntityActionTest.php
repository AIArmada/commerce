<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Customers\Models\Customer;
use AIArmada\FilamentTax\Actions\ValidateExemptableEntityAction;
use AIArmada\Tax\Models\TaxClass;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

uses(FilamentTestCase::class);

function validateExemptableBindOwner(?Model $owner): void
{
    app()->bind(OwnerResolverInterface::class, fn () => new class($owner) implements OwnerResolverInterface
    {
        public function __construct(private ?Model $owner) {}

        public function resolve(): ?RecordReference
        {
            return EloquentRecordReference::fromModel($this->owner);
        }
    });
}

beforeEach(function (): void {
    $taxConfig = require dirname(__DIR__, 5) . '/packages/tax/config/tax.php';
    config()->set('tax.features.exemptions.entities', $taxConfig['features']['exemptions']['entities']);

    $this->originalMorphMap = Relation::morphMap();
});

afterEach(function (): void {
    Relation::morphMap($this->originalMorphMap, false);
});

it('accepts UUID exemptable ids and persists the canonical morph alias', function (): void {
    config()->set('customers.owner.enabled', false);

    Relation::morphMap(['customer' => Customer::class], false);

    Customer::forceCreate([
        'id' => '018f0000-0000-7000-8000-000000000500',
        'first_name' => 'UUID',
        'last_name' => 'Customer',
        'status' => 'active',
    ]);

    $data = app(ValidateExemptableEntityAction::class)->execute([
        'exemptable_type' => Customer::class,
        'exemptable_id' => '018f0000-0000-7000-8000-000000000500',
        'reason' => 'Valid',
    ]);

    expect($data['exemptable_type'])->toBe('customer')
        ->and($data['exemptable_id'])->toBe('018f0000-0000-7000-8000-000000000500');
});

it('resolves a morph alias supplied by an existing exemption form', function (): void {
    config()->set('customers.owner.enabled', false);

    Relation::morphMap(['customer' => Customer::class], false);

    $customer = Customer::factory()->create();

    $data = app(ValidateExemptableEntityAction::class)->execute([
        'exemptable_type' => 'customer',
        'exemptable_id' => $customer->getKey(),
    ]);

    expect($data['exemptable_type'])->toBe('customer')
        ->and($data['exemptable_id'])->toBe((string) $customer->getKey());
});

it('rejects missing exemptable entities', function (): void {
    config()->set('customers.owner.enabled', false);

    expect(fn () => app(ValidateExemptableEntityAction::class)->execute([
        'exemptable_type' => Customer::class,
        'exemptable_id' => 'missing-customer',
    ]))->toThrow(AuthorizationException::class, 'not accessible');
});

it('rejects exemptable types outside the approved whitelist', function (): void {
    expect(fn () => app(ValidateExemptableEntityAction::class)->execute([
        'exemptable_type' => TaxClass::class,
        'exemptable_id' => 'class-id',
    ]))->toThrow(AuthorizationException::class, 'Invalid tax exemption entity');
});

it('rejects exemptable entities outside the current owner scope', function (): void {
    config()->set('customers.owner.enabled', true);
    config()->set('customers.owner.include_global', false);

    $ownerA = User::query()->create([
        'name' => 'Exemptable Owner A',
        'email' => 'exemptable-owner-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Exemptable Owner B',
        'email' => 'exemptable-owner-b@example.com',
        'password' => 'secret',
    ]);

    validateExemptableBindOwner($ownerA);
    $customer = Customer::factory()->create();

    validateExemptableBindOwner($ownerB);

    expect(fn () => app(ValidateExemptableEntityAction::class)->execute([
        'exemptable_type' => Customer::class,
        'exemptable_id' => $customer->getKey(),
    ]))->toThrow(AuthorizationException::class, 'not accessible');
});

it('accepts a host-approved global model without requiring owner columns', function (): void {
    config()->set('tax.features.exemptions.entities.' . User::class, ['label' => 'User', 'global' => true]);
    Relation::morphMap(['user' => User::class], false);
    $user = User::factory()->create();

    $data = app(ValidateExemptableEntityAction::class)->execute([
        'exemptable_type' => 'user',
        'exemptable_id' => $user->getKey(),
    ]);

    expect($data['exemptable_type'])->toBe('user')
        ->and($data['exemptable_id'])->toBe((string) $user->getKey());
});
