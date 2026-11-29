<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Events\Features\Governance\Models\EventApprovalRequest;
use AIArmada\Events\Features\Governance\Models\EventSubmission;
use AIArmada\FilamentEvents\Pages\ApprovalQueue;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

it('only lists approval requests for event submissions', function (): void {
    $owner = User::query()->create([
        'name' => 'Approval Queue Owner',
        'email' => 'approval-queue-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($owner, function (): void {
        $event = Event::factory()->create();
        $submission = EventSubmission::factory()->create([
            'event_id' => $event->id,
        ]);

        EventApprovalRequest::factory()->create([
            'approvable_type' => $submission->getMorphClass(),
            'approvable_id' => $submission->id,
        ]);

        EventApprovalRequest::factory()->create([
            'approvable_type' => Event::class,
            'approvable_id' => $event->id,
        ]);

        $records = (new ApprovalQueue)->table(Table::make(Mockery::mock(HasTable::class)))->getQuery()->get();

        expect($records)->toHaveCount(1)
            ->and($records->first()?->approvable_id)->toBe($submission->id)
            ->and($records->first()?->approvable?->relationLoaded('event'))->toBeTrue();
    });
});

it('authorizes queue actions from scoped eager-loaded rows without extra queries', function (): void {
    $owner = User::query()->create([
        'name' => 'Approval Query Owner',
        'email' => 'approval-query-owner-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $this->actingAs($owner);

    OwnerContext::withOwner($owner, function (): void {
        $event = Event::factory()->create();
        $submission = EventSubmission::factory()->create(['event_id' => $event->id]);

        EventApprovalRequest::factory()->create([
            'approvable_type' => $submission->getMorphClass(),
            'approvable_id' => $submission->id,
        ]);

        $page = new ApprovalQueue;
        $record = $page->table(Table::make(Mockery::mock(HasTable::class)))->getQuery()->get()->firstOrFail();

        expect($record->approvable?->relationLoaded('event'))->toBeTrue()
            ->and($record->approvable?->getRelation('event')?->relationLoaded('owner'))->toBeTrue();

        $method = new ReflectionMethod($page, 'canModerateSubmission');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $allowed = $method->invoke($page, $record);

        DB::disableQueryLog();
        $rowQueries = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(static fn (string $query): bool => str_contains($query, '"events"')
                || str_contains($query, '"event_submissions"')
                || str_contains($query, '"event_approval_requests"'))
            ->values()
            ->all();

        expect($allowed)->toBeTrue()
            ->and($rowQueries)->toBe([]);
    });
});
