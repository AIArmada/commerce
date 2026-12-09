<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentTestCase;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentTax\Policies\TaxExemptionPolicy;
use AIArmada\Tax\Models\TaxExemption;
use Illuminate\Support\Facades\Gate;

uses(FilamentTestCase::class);

it('enforces exemption lifecycle state in record policies', function (): void {
    config()->set('tax.owner.enabled', false);

    foreach (['tax.exemptions.view', 'tax.exemptions.update', 'tax.exemptions.delete', 'tax.exemptions.approve', 'tax.exemptions.reject', 'tax.exemptions.renew', 'tax.exemptions.download'] as $permission) {
        Gate::define($permission, fn (): bool => true);
    }

    $user = User::query()->create([
        'name' => 'Policy State User',
        'email' => 'tax-policy-state@example.com',
        'password' => 'secret',
    ]);

    $policy = new TaxExemptionPolicy;
    $pending = TaxExemption::factory()->forCustomer((string) $user->getKey(), $user->getMorphClass())->pending()->create();
    $approved = TaxExemption::factory()->forCustomer((string) $user->getKey(), $user->getMorphClass())->approved()->create();
    $revoked = TaxExemption::factory()->forCustomer((string) $user->getKey(), $user->getMorphClass())->approved()->create();
    $revoked->revoke();

    expect($policy->update($user, $pending))->toBeTrue()
        ->and($policy->update($user, $approved))->toBeFalse()
        ->and($policy->approve($user, $pending))->toBeTrue()
        ->and($policy->approve($user, $approved))->toBeFalse()
        ->and($policy->approve($user, $revoked->fresh()))->toBeFalse()
        ->and($policy->reject($user, $pending))->toBeTrue()
        ->and($policy->reject($user, $approved))->toBeFalse()
        ->and($policy->renew($user, $approved))->toBeTrue()
        ->and($policy->renew($user, $pending))->toBeFalse()
        ->and($policy->renew($user, $revoked->fresh()))->toBeFalse()
        ->and($policy->download($user, $pending))->toBeTrue();
});
