<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use OwenIt\Auditing\Contracts\Auditable;

it('registers auditing on tax models', function (): void {
    foreach ([TaxClass::class, TaxRate::class, TaxZone::class, TaxExemption::class] as $model) {
        expect(class_uses_recursive($model))->toContain(HasCommerceAudit::class)
            ->and(is_subclass_of($model, Auditable::class))->toBeTrue();
    }
});
