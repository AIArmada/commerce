<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\CommerceSupport\Architecture;

use AIArmada\Commerce\StaticAnalysis\ShippingSupplementalMutationRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/** @extends RuleTestCase<ShippingSupplementalMutationRule> */
final class ShippingSupplementalMutationRuleTest extends RuleTestCase
{
    protected function getRule(): Rule
    {
        return new ShippingSupplementalMutationRule($this->fixtureRoot());
    }

    public function test_only_owning_feature_write_locations_may_mutate_supplemental_resources(): void
    {
        foreach (['jnt', 'shipping'] as $package) {
            $base = $this->fixtureRoot() . "/packages/{$package}/src/Features/FixturePolicy";
            $relative = "packages/{$package}/src/Features/FixturePolicy/Queries/UnregisteredWriter.php";
            $message = "Unregistered storage write in '{$relative}'. Move mutations into the owning feature's Actions/ or Persistence/ class and declare the resource in feature.json.";

            $this->analyse([$base . '/Actions/RegisteredWriter.php'], []);
            $this->analyse([$base . '/Queries/UnregisteredWriter.php'], [
                [$message, 17],
                [$message, 18],
                [$message, 19],
                [$message, 20],
            ]);
        }
    }

    private function fixtureRoot(): string
    {
        return dirname(__DIR__, 3) . '/Fixtures/CommercePolicy';
    }
}
