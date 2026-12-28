<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Features\Segmentation\Actions\AssignCustomerToSegment;
use AIArmada\Customers\Features\Segmentation\Actions\RebuildAllSegments;
use AIArmada\Customers\Features\Segmentation\Actions\RemoveCustomerFromSegment;
use AIArmada\Customers\Features\Segmentation\Events\CustomerSegmentChanged;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Features\Segmentation\Services\SegmentationService;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;

/**
 * @param  array<string, mixed>  $attributes
 */
function createSegmentationServiceTestCustomer(array $attributes): Customer
{
    $restricted = [];

    foreach (['user_id', 'status', 'is_guest', 'accepts_marketing', 'created_at', 'updated_at'] as $key) {
        if (array_key_exists($key, $attributes)) {
            $restricted[$key] = $attributes[$key];
            unset($attributes[$key]);
        }
    }

    $customer = Customer::query()->create($attributes);

    if ($restricted !== []) {
        $customer->forceFill($restricted)->save();
    }

    return $customer;
}

describe('SegmentationService', function (): void {
    beforeEach(function (): void {
        $this->service = new SegmentationService(
            new AssignCustomerToSegment,
            new RemoveCustomerFromSegment,
            new RebuildAllSegments,
        );
    });

    describe('rebuildAllSegments', function (): void {
        it('returns results for automatic segments', function (): void {
            $segment = Segment::create([
                'name' => 'Rebuild All ' . uniqid(),
                'slug' => 'rebuild-all-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [],
            ]);

            $owner = OwnerContext::resolve();
            expect($owner)->not->toBeNull();

            $results = $this->service->rebuildAllSegments($owner);

            expect($results)->toHaveKey($segment->name, 0);
        });
    });

    describe('rebuildSegment', function (): void {
        it('returns 0 for manual segment', function (): void {
            $segment = Segment::create([
                'name' => 'Manual Rebuild ' . uniqid(),
                'slug' => 'manual-rebuild-' . uniqid(),
                'is_automatic' => false,
            ]);

            $count = $this->service->rebuildSegment($segment);

            expect($count)->toBe(0);
        });

        it('rebuilds automatic segment', function (): void {
            $segment = Segment::create([
                'name' => 'Auto Rebuild ' . uniqid(),
                'slug' => 'auto-rebuild-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            createSegmentationServiceTestCustomer([
                'first_name' => 'Rebuild',
                'last_name' => 'Event',
                'email' => 'rebuild-event-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $count = $this->service->rebuildSegment($segment);

            expect($count)->toBe(1);
        });
    });

    describe('evaluateCustomer', function (): void {
        it('automatically updates automatic segment membership when a customer is saved', function (): void {
            $segment = Segment::create([
                'name' => 'Automatic Membership ' . uniqid(),
                'slug' => 'automatic-membership-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'operator' => '=', 'value' => true],
                ],
            ]);

            $customer = createSegmentationServiceTestCustomer([
                'first_name' => 'Automatic',
                'last_name' => 'Member',
                'email' => 'automatic-member-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            expect($customer->fresh()->segments()->whereKey($segment->getKey())->exists())->toBeTrue();

            $customer->forceFill(['accepts_marketing' => false])->save();

            expect($customer->fresh()->segments()->whereKey($segment->getKey())->exists())->toBeFalse();
        });

        it('does not auto-assign segments when auto_assign is disabled', function (): void {
            config()->set('customers.features.segments.auto_assign', false);

            $segment = Segment::create([
                'name' => 'Disabled Auto Membership ' . uniqid(),
                'slug' => 'disabled-auto-membership-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'operator' => '=', 'value' => true],
                ],
            ]);

            $customer = createSegmentationServiceTestCustomer([
                'first_name' => 'Manual',
                'last_name' => 'Member',
                'email' => 'manual-member-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            expect($customer->fresh()->segments()->whereKey($segment->getKey())->exists())->toBeFalse();
        });

        it('honors segment condition operators in query and in-memory paths', function (): void {
            $service = new SegmentationService(
                new AssignCustomerToSegment,
                new RemoveCustomerFromSegment,
                new RebuildAllSegments,
            );

            $older = createSegmentationServiceTestCustomer([
                'first_name' => 'Older',
                'last_name' => 'Customer',
                'email' => 'older-operator-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
                'created_at' => now()->subDays(10),
            ]);
            $newer = createSegmentationServiceTestCustomer([
                'first_name' => 'Newer',
                'last_name' => 'Customer',
                'email' => 'newer-operator-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
                'created_at' => now()->subDays(3),
            ]);

            $recent = Segment::create([
                'name' => 'Recent ' . uniqid(),
                'slug' => 'recent-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'created_days_ago', 'operator' => '<=', 'value' => 7],
                ],
            ]);
            $olderThan = Segment::create([
                'name' => 'Older ' . uniqid(),
                'slug' => 'older-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'created_days_ago', 'operator' => '>=', 'value' => 7],
                ],
            ]);
            $notActive = Segment::create([
                'name' => 'Not Active ' . uniqid(),
                'slug' => 'not-active-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'status', 'operator' => '!=', 'value' => 'active'],
                ],
            ]);

            expect($service->customerMatchesSegment($newer, $recent))->toBeTrue()
                ->and($service->customerMatchesSegment($older, $recent))->toBeFalse()
                ->and($recent->matchingCustomersQuery()->pluck('id')->all())->toContain($newer->id)
                ->and($recent->matchingCustomersQuery()->pluck('id')->all())->not->toContain($older->id)
                ->and($service->customerMatchesSegment($older, $olderThan))->toBeTrue()
                ->and($service->customerMatchesSegment($newer, $olderThan))->toBeFalse()
                ->and($olderThan->matchingCustomersQuery()->pluck('id')->all())->toContain($older->id)
                ->and($olderThan->matchingCustomersQuery()->pluck('id')->all())->not->toContain($newer->id)
                ->and($service->customerMatchesSegment($newer, $notActive))->toBeFalse()
                ->and($notActive->matchingCustomersQuery()->pluck('id')->all())->not->toContain($newer->id);
        });

        it('evaluates customer for all automatic segments', function (): void {
            Event::fake([CustomerSegmentChanged::class]);

            $segment = Segment::create([
                'name' => 'Evaluate ' . uniqid(),
                'slug' => 'evaluate-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            $customer = createSegmentationServiceTestCustomer([
                'first_name' => 'Evaluate',
                'last_name' => 'Me',
                'email' => 'evaluate-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $this->service->evaluateCustomer($customer);

            Event::assertDispatched(CustomerSegmentChanged::class);
        });

        it('preserves manual segment memberships', function (): void {
            $manualSegment = Segment::create([
                'name' => 'Manual Preserve ' . uniqid(),
                'slug' => 'manual-preserve-' . uniqid(),
                'is_automatic' => false,
            ]);

            $customer = Customer::create([
                'first_name' => 'Manual',
                'last_name' => 'Preserve',
                'email' => 'manual-preserve-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
            ]);

            $customer->segments()->attach($manualSegment->id);

            $this->service->evaluateCustomer($customer);

            expect($customer->fresh()->segments->pluck('id'))->toContain($manualSegment->id);
        });
    });

    describe('customerMatchesSegment', function (): void {
        it('returns false for empty conditions', function (): void {
            $customer = Customer::create([
                'first_name' => 'Empty',
                'last_name' => 'Conditions',
                'email' => 'empty-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
            ]);

            $segment = Segment::create([
                'name' => 'Empty Cond ' . uniqid(),
                'slug' => 'empty-cond-' . uniqid(),
                'conditions' => [],
            ]);

            expect($this->service->customerMatchesSegment($customer, $segment))->toBeFalse();
        });

        it('matches accepts_marketing condition', function (): void {
            $customer = createSegmentationServiceTestCustomer([
                'first_name' => 'Marketing',
                'last_name' => 'Yes',
                'email' => 'marketing-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $segment = Segment::create([
                'name' => 'Marketing ' . uniqid(),
                'slug' => 'marketing-' . uniqid(),
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            expect($this->service->customerMatchesSegment($customer, $segment))->toBeTrue();
        });

        it('matches status condition', function (): void {
            $customer = Customer::create([
                'first_name' => 'Status',
                'last_name' => 'Active',
                'email' => 'status-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
            ]);

            $segment = Segment::create([
                'name' => 'Status ' . uniqid(),
                'slug' => 'status-' . uniqid(),
                'conditions' => [
                    ['field' => 'status', 'value' => 'active'],
                ],
            ]);

            expect($this->service->customerMatchesSegment($customer, $segment))->toBeTrue();
        });

        it('matches created_days_ago condition', function (): void {
            $customer = createSegmentationServiceTestCustomer([
                'first_name' => 'Old',
                'last_name' => 'Customer',
                'email' => 'old-customer-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'created_at' => now()->subDays(10),
            ]);

            $segment = Segment::create([
                'name' => 'Veteran ' . uniqid(),
                'slug' => 'veteran-' . uniqid(),
                'conditions' => [
                    ['field' => 'created_days_ago', 'value' => 7],
                ],
            ]);

            expect($this->service->customerMatchesSegment($customer, $segment))->toBeTrue();
        });
    });

    it('adds and removes a manual segment membership', function (): void {
        $segment = Segment::create([
            'name' => 'Manual Membership ' . uniqid(),
            'slug' => 'manual-membership-' . uniqid(),
            'is_automatic' => false,
        ]);

        $customer = Customer::create([
            'first_name' => 'Manual',
            'last_name' => 'Member',
            'email' => 'manual-membership-' . uniqid() . '@example.com',
            'status' => CustomerStatus::Active,
        ]);

        expect($this->service->addToSegment($customer, $segment))->toBeTrue()
            ->and($customer->fresh()->segments->pluck('id'))->toContain($segment->id)
            ->and($this->service->addToSegment($customer, $segment))->toBeFalse();

        expect($this->service->removeFromSegment($customer, $segment))->toBeTrue()
            ->and($customer->fresh()->segments->pluck('id'))->not->toContain($segment->id)
            ->and($this->service->removeFromSegment($customer, $segment))->toBeFalse();
    });

    describe('getSegmentStats', function (): void {
        it('returns stats for segment with customers', function (): void {
            $segment = Segment::create([
                'name' => 'Stats ' . uniqid(),
                'slug' => 'stats-' . uniqid(),
            ]);

            $customer1 = createSegmentationServiceTestCustomer([
                'first_name' => 'Stats',
                'last_name' => 'One',
                'email' => 'stats-one-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $customer2 = Customer::create([
                'first_name' => 'Stats',
                'last_name' => 'Two',
                'email' => 'stats-two-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => false,
            ]);

            app(AssignCustomerToSegment::class)->execute($customer1, $segment);
            app(AssignCustomerToSegment::class)->execute($customer2, $segment);

            $stats = $this->service->getSegmentStats($segment);

            expect($stats['customer_count'])->toBe(2)
                ->and($stats['marketing_opted_in'])->toBe(1)
                ->and($stats['marketing_opted_in_percentage'])->toBe(50.0);
        });

        it('returns zero stats for empty segment', function (): void {
            $segment = Segment::create([
                'name' => 'Empty Stats ' . uniqid(),
                'slug' => 'empty-stats-' . uniqid(),
            ]);

            $stats = $this->service->getSegmentStats($segment);

            expect($stats['customer_count'])->toBe(0)
                ->and($stats['marketing_opted_in'])->toBe(0);
        });
    });
});

it('rejects membership writes for a segment deleted after it was loaded', function (): void {
    config()->set('customers.owner.enabled', false);
    $customer = Customer::create(['first_name' => 'Stale', 'last_name' => 'Segment']);
    $segment = Segment::create(['name' => 'Deleted Segment', 'slug' => 'deleted-segment']);
    Segment::query()->whereKey($segment->id)->delete();

    Event::fake([CustomerSegmentChanged::class]);

    expect(fn () => app(AssignCustomerToSegment::class)->execute($customer, $segment))
        ->toThrow(ModelNotFoundException::class);
    expect(fn () => app(RemoveCustomerFromSegment::class)->execute($customer, $segment))
        ->toThrow(ModelNotFoundException::class);

    Event::assertNotDispatched(CustomerSegmentChanged::class);
});
