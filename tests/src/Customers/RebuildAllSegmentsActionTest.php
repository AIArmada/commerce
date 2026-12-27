<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Customers\Enums\CustomerStatus;
use AIArmada\Customers\Features\Segmentation\Actions\RebuildAllSegments;
use AIArmada\Customers\Features\Segmentation\Events\CustomerSegmentChanged;
use AIArmada\Customers\Features\Segmentation\Models\Segment;
use AIArmada\Customers\Models\Customer;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/Fixtures/CustomersTestOwner.php';

/**
 * @param  array<string, mixed>  $attributes
 */
function createRebuildActionTestCustomer(array $attributes): Customer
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

describe('RebuildAllSegments', function (): void {
    beforeEach(function (): void {
        $this->action = new RebuildAllSegments;
    });

    describe('forOwner', function (): void {
        beforeEach(function (): void {
            Schema::dropIfExists('test_owners');

            Schema::create('test_owners', function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->string('name');
                $table->timestamps();
            });
        });

        it('returns results keyed by segment name', function (): void {
            /** @var Model $owner */
            $owner = CustomersTestOwner::query()->create(['name' => 'Owner']);

            $segment = OwnerContext::withOwner($owner, fn (): Segment => Segment::create([
                'name' => 'ForOwner ' . uniqid(),
                'slug' => 'forowner-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]));

            OwnerContext::withOwner($owner, function (): void {
                createRebuildActionTestCustomer([
                    'first_name' => 'For',
                    'last_name' => 'Owner',
                    'email' => 'for-owner-' . uniqid() . '@example.com',
                    'status' => CustomerStatus::Active,
                    'accepts_marketing' => true,
                ]);
            });

            $results = $this->action->forOwner($owner);

            expect($results)->toBe([$segment->name => 1]);
        });
    });

    describe('rebuildSegment', function (): void {
        it('returns customer count for automatic segment', function (): void {
            $segment = Segment::create([
                'name' => 'Rebuild Action ' . uniqid(),
                'slug' => 'rebuild-action-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            createRebuildActionTestCustomer([
                'first_name' => 'Action',
                'last_name' => 'Test',
                'email' => 'action-test-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $count = $this->action->rebuildSegment($segment);

            expect($count)->toBe(1);
        });

        it('writes a large membership diff in bounded batches', function (): void {
            Event::fake([CustomerSegmentChanged::class]);

            $segment = Segment::create([
                'name' => 'Large Rebuild',
                'slug' => 'large-rebuild',
                'is_automatic' => true,
                'conditions' => [['field' => 'accepts_marketing', 'value' => true]],
            ]);

            foreach (array_chunk(range(1, 401), 100) as $chunk) {
                DB::table((new Customer)->getTable())->insert(array_map(static fn (int $number): array => [
                    'id' => (string) Str::uuid(),
                    'owner_type' => $segment->owner_type,
                    'owner_id' => $segment->owner_id,
                    'first_name' => 'Customer',
                    'last_name' => (string) $number,
                    'accepts_marketing' => true,
                ], $chunk));
            }

            DB::enableQueryLog();

            try {
                $count = $this->action->rebuildSegment($segment);
                $pivotInserts = array_filter(DB::getQueryLog(), static fn (array $entry): bool => str_contains($entry['query'], 'insert')
                    && str_contains($entry['query'], $segment->customers()->getTable()));
            } finally {
                DB::disableQueryLog();
                DB::flushQueryLog();
            }

            expect($count)->toBe(401)
                ->and($segment->customers()->count())->toBe(401)
                ->and($pivotInserts)->toHaveCount(3);
            Event::assertDispatchedTimes(CustomerSegmentChanged::class, 401);
        });

        it('returns existing count for manual segment without changes', function (): void {
            $segment = Segment::create([
                'name' => 'Manual Count ' . uniqid(),
                'slug' => 'manual-count-' . uniqid(),
                'is_automatic' => false,
            ]);

            $count = $this->action->rebuildSegment($segment);

            expect($count)->toBe(0);
        });

        it('fires events for added customers', function (): void {
            Event::fake([CustomerSegmentChanged::class]);

            $segment = Segment::create([
                'name' => 'Event Add ' . uniqid(),
                'slug' => 'event-add-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            $customer = createRebuildActionTestCustomer([
                'first_name' => 'Event',
                'last_name' => 'Add',
                'email' => 'event-add-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $this->action->rebuildSegment($segment);

            Event::assertDispatched(CustomerSegmentChanged::class, function (CustomerSegmentChanged $event) use ($customer, $segment): bool {
                return $event->customer->id === $customer->id
                    && $event->segment->id === $segment->id
                    && $event->action === 'added';
            });
        });

        it('fires events for removed customers', function (): void {
            Event::fake([CustomerSegmentChanged::class]);

            $segment = Segment::create([
                'name' => 'Event Remove ' . uniqid(),
                'slug' => 'event-remove-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            $customer = Customer::create([
                'first_name' => 'Event',
                'last_name' => 'Remove',
                'email' => 'event-remove-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => false,
            ]);

            $segment->customers()->attach($customer->id);

            $this->action->rebuildSegment($segment);

            Event::assertDispatched(CustomerSegmentChanged::class, function (CustomerSegmentChanged $event) use ($customer, $segment): bool {
                return $event->customer->id === $customer->id
                    && $event->segment->id === $segment->id
                    && $event->action === 'removed';
            });
        });

        it('syncs matching customers to the segment', function (): void {
            $segment = Segment::create([
                'name' => 'Sync Test ' . uniqid(),
                'slug' => 'sync-test-' . uniqid(),
                'is_automatic' => true,
                'conditions' => [
                    ['field' => 'accepts_marketing', 'value' => true],
                ],
            ]);

            $matching = createRebuildActionTestCustomer([
                'first_name' => 'Sync',
                'last_name' => 'Match',
                'email' => 'sync-match-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => true,
            ]);

            $nonMatching = Customer::create([
                'first_name' => 'Sync',
                'last_name' => 'NoMatch',
                'email' => 'sync-nomatch-' . uniqid() . '@example.com',
                'status' => CustomerStatus::Active,
                'accepts_marketing' => false,
            ]);

            $segment->customers()->syncWithoutDetaching([$matching->id, $nonMatching->id]);

            $this->action->rebuildSegment($segment);

            $segmentCustomers = $segment->fresh()->customers;

            expect($segmentCustomers->pluck('id'))->toContain($matching->id);
            expect($segmentCustomers->pluck('id'))->not->toContain($nonMatching->id);
        });
    });

});

it('resolves the segment membership pivot table with the table_prefix fallback', function (): void {
    $originalTables = config('customers.database.tables');
    $originalPrefix = config('customers.database.table_prefix');

    $tables = is_array($originalTables) ? $originalTables : [];
    unset($tables['segment_customer']);
    config()->set('customers.database.tables', $tables);
    config()->set('customers.database.table_prefix', 'prefixed_');

    Schema::dropIfExists('prefixed_segment_customer');
    Schema::create('prefixed_segment_customer', function (Blueprint $table): void {
        $table->uuid('segment_id');
        $table->uuid('customer_id');
        $table->timestamps();
    });

    try {
        $segment = Segment::create([
            'name' => 'Prefix Pivot ' . uniqid(),
            'slug' => 'prefix-pivot-' . uniqid(),
            'is_automatic' => true,
            'conditions' => [
                ['field' => 'accepts_marketing', 'operator' => '=', 'value' => true],
            ],
        ]);

        createRebuildActionTestCustomer([
            'first_name' => 'Prefix',
            'last_name' => 'Member',
            'email' => 'prefix-member-' . uniqid() . '@example.com',
            'status' => CustomerStatus::Active,
            'accepts_marketing' => true,
        ]);

        expect(app(RebuildAllSegments::class)->rebuildSegment($segment))->toBe(1)
            ->and($segment->customers()->count())->toBe(1);
    } finally {
        Schema::dropIfExists('prefixed_segment_customer');
        config()->set('customers.database.tables', $originalTables);
        config()->set('customers.database.table_prefix', $originalPrefix);
    }
});

it('rejects rebuilding a segment with a missing owner instead of using an orphaned owner context', function (): void {
    config()->set('customers.owner.enabled', true);
    $owner = User::factory()->create(['name' => 'Deleted segment owner']);
    $segment = OwnerContext::withOwner($owner, fn (): Segment => Segment::query()->create([
        'name' => 'Orphan segment',
        'slug' => 'orphan-segment',
        'is_automatic' => true,
    ]));

    $owner->delete();

    expect(fn () => OwnerContext::withOwner($owner, fn () => app(RebuildAllSegments::class)->rebuildSegment($segment)))
        ->toThrow(ModelNotFoundException::class);
});
