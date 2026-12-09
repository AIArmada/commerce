<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\CommerceSupport\Architecture;

use AIArmada\Commerce\StaticAnalysis\FilamentAdapterMutationRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<FilamentAdapterMutationRule> */
final class FilamentAdapterMutationRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new FilamentAdapterMutationRule($this->fixtureRoot());
    }

    public function test_adapter_mutations_must_delegate_to_domain_packages(): void
    {
        $message = 'Storage mutation belongs in the owning domain package. Call its API from the Filament adapter.';

        foreach (['filament-events', 'filament-jnt', 'filament-shipping'] as $package) {
            $this->analyse([$this->fixtureRoot() . "/packages/{$package}/src/Mutations.php"], [
                [$message, 14],
                [$message, 15],
                [$message, 16],
                [$message, 17],
            ]);
        }
    }

    public function test_domain_package_is_outside_adapter_policy(): void
    {
        $this->analyse([$this->fixtureRoot() . '/packages/events/src/Mutations.php'], []);
    }

    private function fixtureRoot(): string
    {
        return dirname(__DIR__, 3) . '/Fixtures/CommercePolicy';
    }
}
