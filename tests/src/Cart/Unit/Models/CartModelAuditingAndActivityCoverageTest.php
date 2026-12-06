<?php

declare(strict_types=1);

use AIArmada\Cart\Features\Conditions\Models\Condition;
use AIArmada\Cart\Features\LiveCart\Models\CartModel;
use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use OwenIt\Auditing\Contracts\Auditable;

it('cart and condition models are auditable and activity loggable', function (): void {
    foreach ([CartModel::class, Condition::class] as $model) {
        $traits = class_uses_recursive($model);

        expect($traits)->toContain(HasCommerceAudit::class)
            ->and($traits)->toContain(LogsCommerceActivity::class)
            ->and(in_array(Auditable::class, class_implements($model), true))->toBeTrue();
    }
});
