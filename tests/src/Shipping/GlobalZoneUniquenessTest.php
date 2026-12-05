<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Shipping\Features\Rates\Models\ShippingZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('enforces deterministic global shipping zone uniqueness', function (): void {
    config()->set('shipping.owner.enabled', true);

    OwnerContext::withOwner(null, function (): void {
        ShippingZone::query()->create(['name' => 'Global Zone', 'code' => 'GLOBAL', 'type' => 'country']);
        expect(fn () => DB::transaction(fn () => ShippingZone::query()->create([
            'name' => 'Duplicate Global Zone', 'code' => 'GLOBAL', 'type' => 'country',
        ])))->toThrow(QueryException::class);
        expect(ShippingZone::query()->globalOnly()->where('code', 'GLOBAL')->sole()->owner_scope)
            ->toBe(OwnerScopeKey::GLOBAL);
    });
});
