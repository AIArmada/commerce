<?php

declare(strict_types=1);

use AIArmada\Cart\Conditions\ConditionTargetBuilder;
use AIArmada\Cart\Conditions\Enums\ConditionApplication;
use AIArmada\Cart\Conditions\Enums\ConditionPhase;
use AIArmada\Cart\Conditions\Enums\ConditionScope;
use AIArmada\Cart\Conditions\Target;

describe('Target', function (): void {
    it('creates canonical default target builders', function (): void {
        foreach ([
            [Target::items(), ConditionScope::ITEMS, ConditionPhase::ITEM_DISCOUNT, ConditionApplication::PER_ITEM],
            [Target::cart(), ConditionScope::CART, ConditionPhase::CART_SUBTOTAL, ConditionApplication::AGGREGATE],
            [Target::custom(), ConditionScope::CUSTOM, ConditionPhase::CUSTOM, ConditionApplication::AGGREGATE],
        ] as [$builder, $scope, $phase, $application]) {
            expect($builder)->toBeInstanceOf(ConditionTargetBuilder::class);

            $target = $builder->build();

            expect($target->scope)->toBe($scope)
                ->and($target->phase)->toBe($phase)
                ->and($target->application)->toBe($application);
        }
    });

    it('supports chaining for items target', function (): void {
        $target = Target::items()
            ->phase(ConditionPhase::ITEM_POST)
            ->applyPerUnit()
            ->build();

        expect($target->scope)->toBe(ConditionScope::ITEMS)
            ->and($target->phase)->toBe(ConditionPhase::ITEM_POST)
            ->and($target->application)->toBe(ConditionApplication::PER_UNIT);
    });

    it('supports chaining for cart target', function (): void {
        $target = Target::cart()
            ->phase(ConditionPhase::GRAND_TOTAL)
            ->build();

        expect($target->scope)->toBe(ConditionScope::CART)
            ->and($target->phase)->toBe(ConditionPhase::GRAND_TOTAL);
    });
});
