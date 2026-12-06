<?php

declare(strict_types=1);

use AIArmada\FilamentCashierChip\Resources\CustomerResource\Schemas\CustomerInfolist;
use AIArmada\FilamentCashierChip\Resources\CustomerResource\Tables\CustomerTable;
use Illuminate\Database\Eloquent\Model;

it('resolves subscriptions relation name for customer table and infolist', function (): void {
    $subscriptionsModel = new class extends Model
    {
        public function subscriptions(): object
        {
            return new stdClass;
        }
    };

    $chipSubscriptionsModel = new class extends Model
    {
        public function chipSubscriptions(): object
        {
            return new stdClass;
        }
    };

    $noSubscriptionsModel = new class extends Model {};

    foreach ([CustomerTable::class, CustomerInfolist::class] as $component) {
        $resolver = new ReflectionMethod($component, 'resolveSubscriptionsRelationName');

        expect($resolver->invoke(null, $subscriptionsModel))->toBe('subscriptions')
            ->and($resolver->invoke(null, $chipSubscriptionsModel))->toBe('chipSubscriptions')
            ->and($resolver->invoke(null, $noSubscriptionsModel))->toBeNull();
    }
});

it('does not throw when resolving trial state for billable models without a generic trial column', function (): void {
    $trialEndsAt = new ReflectionMethod(CustomerTable::class, 'trialEndsAt');
    $querySupport = new ReflectionMethod(CustomerTable::class, 'supportsGenericTrialQuery');

    $record = new class extends Model
    {
        protected $table = 'users';

        protected $guarded = [];
    };

    expect($trialEndsAt->invoke(null, $record))->toBeNull()
        ->and($querySupport->invoke(null, $record))->toBeFalse();
});
