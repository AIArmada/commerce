<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\OwnerModelLookup;
use AIArmada\Vouchers\Data\VoucherValidationResult;
use AIArmada\Vouchers\Features\CartIntegration\Api\VoucherValidation as VoucherValidator;
use AIArmada\Vouchers\Features\Lifecycle\Api\VoucherEligibility;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

describe('VoucherValidator', function (): void {
    beforeEach(function (): void {
        app()->forgetInstance(OwnerResolverInterface::class);
    });

    /**
     * Helper to get a VoucherValidator instance from the container.
     */
    function makeVoucherValidator(): VoucherValidator
    {
        return app(VoucherValidator::class);
    }

    describe('lifecycle owner resolution', function (): void {
        it('returns null when owner is disabled', function (): void {
            config(['vouchers.owner.enabled' => false]);

            $validator = app(VoucherEligibility::class);

            $reflection = new ReflectionClass($validator);
            $method = $reflection->getMethod('resolveOwner');

            $result = $method->invoke($validator);

            expect($result)->toBeNull();
        });

        it('calls resolver when owner is enabled', function (): void {
            config(['vouchers.owner.enabled' => true]);

            $mockOwner = Mockery::mock(Model::class);
            $ownerResolver = Mockery::mock(OwnerResolverInterface::class);
            $reference = new RecordReference('test-owner', 'test-id');
            $ownerResolver->shouldReceive('resolve')->once()->andReturn($reference);
            $lookup = new class($mockOwner)
            {
                public function __construct(private Model $model) {}

                public function resolve(RecordReference $reference): Model
                {
                    return $this->model;
                }
            };
            app()->instance(OwnerModelLookup::class, $lookup);

            app()->instance(OwnerResolverInterface::class, $ownerResolver);

            $validator = app(VoucherEligibility::class);

            $reflection = new ReflectionClass($validator);
            $method = $reflection->getMethod('resolveOwner');

            $result = $method->invoke($validator);

            expect($result)->toBe($mockOwner);
        });
    });

    it('reads supported cart totals and treats unsupported input as zero', function (): void {
        config(['vouchers.owner.enabled' => false]);

        $cart = new class
        {
            public function getRawSubtotalWithoutConditions(): int
            {
                return 15000;
            }
        };

        $validator = makeVoucherValidator();
        $method = new ReflectionMethod($validator, 'getCartTotal');

        expect($method->invoke($validator, $cart))->toBe(15000)
            ->and($method->invoke($validator, ['total' => 20000]))->toBe(20000)
            ->and($method->invoke($validator, ['total' => '25000']))->toBe(25000)
            ->and($method->invoke($validator, 'invalid'))->toBe(0)
            ->and($method->invoke($validator, ['items' => [], 'count' => 0]))->toBe(0);
    });

    describe('getUser method', function (): void {
        it('returns null when Auth user is null', function (): void {
            config(['vouchers.owner.enabled' => false]);
            Auth::shouldReceive('user')->andReturn(null);

            $validator = makeVoucherValidator();

            $reflection = new ReflectionClass($validator);
            $method = $reflection->getMethod('getUser');

            $result = $method->invoke($validator);

            expect($result)->toBeNull();
        });

        it('returns null when Auth user is not a Model', function (): void {
            config(['vouchers.owner.enabled' => false]);

            $nonModelUser = new stdClass;
            $nonModelUser->id = 123;

            Auth::shouldReceive('user')->andReturn($nonModelUser);

            $validator = makeVoucherValidator();

            $reflection = new ReflectionClass($validator);
            $method = $reflection->getMethod('getUser');

            $result = $method->invoke($validator);

            expect($result)->toBeNull();
        });

        it('returns Model when Auth user is a Model', function (): void {
            config(['vouchers.owner.enabled' => false]);

            $mockUser = Mockery::mock(Model::class);
            Auth::shouldReceive('user')->andReturn($mockUser);

            $validator = makeVoucherValidator();

            $reflection = new ReflectionClass($validator);
            $method = $reflection->getMethod('getUser');

            $result = $method->invoke($validator);

            expect($result)->toBe($mockUser);
        });
    });

    describe('eligibility actor identity', function (): void {
        it('passes the authenticated morph identity to lifecycle eligibility', function (): void {
            $user = Mockery::mock(Model::class);
            $user->shouldReceive('getMorphClass')->once()->andReturn('user');
            $user->shouldReceive('getKey')->once()->andReturn(123);
            Auth::shouldReceive('user')->andReturn($user);

            $eligibility = Mockery::mock(VoucherEligibility::class);
            $eligibility->shouldReceive('validate')->once()->with('CODE', 'MYR', 'user', '123')
                ->andReturn(VoucherValidationResult::invalid('Not eligible'));
            app()->instance(VoucherEligibility::class, $eligibility);
            app()->forgetInstance(VoucherValidator::class);

            expect(makeVoucherValidator()->validate('CODE', ['currency' => 'MYR'])->isValid)->toBeFalse();
        });

        it('passes no actor identity for a guest', function (): void {
            Auth::shouldReceive('user')->andReturn(null);

            $eligibility = Mockery::mock(VoucherEligibility::class);
            $eligibility->shouldReceive('validate')->once()->with('CODE', 'MYR', null, null)
                ->andReturn(VoucherValidationResult::invalid('Sign in to use this voucher.'));
            app()->instance(VoucherEligibility::class, $eligibility);
            app()->forgetInstance(VoucherValidator::class);

            expect(makeVoucherValidator()->validate('CODE', ['currency' => 'MYR'])->isValid)->toBeFalse();
        });
    });

    afterEach(function (): void {
        Mockery::close();
    });
});
