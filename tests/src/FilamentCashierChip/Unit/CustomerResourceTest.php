<?php

declare(strict_types=1);

use AIArmada\FilamentCashierChip\Resources\CustomerResource\Schemas\CustomerInfolist;
use AIArmada\FilamentCashierChip\Resources\CustomerResource\Tables\CustomerTable;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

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

it('returns CarbonImmutable trial end dates for table and infolist helpers', function (): void {
    $immutable = CarbonImmutable::parse('2026-06-01 12:30:00', 'UTC');
    $mutable = Carbon::parse('2026-06-02 15:45:00', 'Asia/Kuala_Lumpur');
    $stringValue = '2026-06-03 08:00:00';

    $makeRecord = static function (mixed $value): Model {
        $record = new class extends Model
        {
            protected $guarded = [];
        };
        $record->setRawAttributes(['trial_ends_at' => $value]);

        return $record;
    };

    foreach ([CustomerTable::class, CustomerInfolist::class] as $component) {
        $trialEndsAt = new ReflectionMethod($component, 'trialEndsAt');

        $fromImmutable = $trialEndsAt->invoke(null, $makeRecord($immutable));
        $fromMutable = $trialEndsAt->invoke(null, $makeRecord($mutable));
        $fromString = $trialEndsAt->invoke(null, $makeRecord($stringValue));

        expect($fromImmutable)->toBe($immutable)
            ->and($fromMutable)->toBeInstanceOf(CarbonImmutable::class)
            ->and($fromMutable?->toIso8601String())->toBe($mutable->toIso8601String())
            ->and($fromString)->toBeInstanceOf(CarbonImmutable::class)
            ->and($fromString?->format('Y-m-d H:i:s'))->toBe($stringValue)
            ->and($trialEndsAt->invoke(null, $makeRecord('')))->toBeNull()
            ->and($trialEndsAt->invoke(null, $makeRecord(null)))->toBeNull();
    }
});
