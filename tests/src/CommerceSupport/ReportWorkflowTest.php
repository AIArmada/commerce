<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\ExtractionRaceDatabase;
use AIArmada\CommerceSupport\Features\Reporting\Actions\CreateReport;
use AIArmada\CommerceSupport\Features\Reporting\Actions\DeleteReports;
use AIArmada\CommerceSupport\Features\Reporting\Actions\TransitionReport;
use AIArmada\CommerceSupport\Features\Reporting\Actions\UpdateReport;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportSeverity;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use AIArmada\CommerceSupport\Features\Reporting\Models\Report;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\NotificationPreference;
use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    Schema::dropIfExists('reports');
    Schema::create('reports', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('reportable_type');
        $table->string('reportable_id');
        $table->string('reporter_type')->nullable();
        $table->string('reporter_id')->nullable();
        $table->string('reporter_fingerprint', 128)->nullable();
        $table->string('report_type');
        $table->string('status');
        $table->string('severity');
        $table->string('title')->nullable();
        $table->text('message')->nullable();
        $table->string('reviewed_by_type')->nullable();
        $table->string('reviewed_by_id')->nullable();
        $table->timestampTz('reported_at')->nullable();
        $table->timestampTz('triaged_at')->nullable();
        $table->timestampTz('resolved_at')->nullable();
        $table->timestampTz('dismissed_at')->nullable();
        $table->timestampTz('last_state_change_at')->nullable();
        $table->text('resolution')->nullable();
        $table->text('internal_notes')->nullable();
        $table->jsonb('metadata')->nullable();
        $table->timestampsTz();
    });
});

it('ignores privileged report fields passed to mass assignment', function (): void {
    $report = new Report([
        'report_type' => 'spam',
        'title' => 'Looks spammy',
        'status' => 'resolved',
        'severity' => 'critical',
        'reporter_type' => 'App\\Models\\Admin',
        'reporter_id' => 'admin-1',
        'reviewed_by_type' => 'App\\Models\\Admin',
        'reviewed_by_id' => 'admin-1',
        'resolution' => 'forged',
        'internal_notes' => 'forged',
        'resolved_at' => '2025-01-01 00:00:00',
    ]);

    expect($report->report_type)->toBe('spam')
        ->and($report->title)->toBe('Looks spammy')
        ->and($report->status)->toBe(ReportStatus::Open)
        ->and($report->severity)->toBe(ReportSeverity::Medium)
        ->and($report->getAttribute('reporter_type'))->toBeNull()
        ->and($report->getAttribute('reporter_id'))->toBeNull()
        ->and($report->getAttribute('reviewed_by_type'))->toBeNull()
        ->and($report->getAttribute('reviewed_by_id'))->toBeNull()
        ->and($report->getAttribute('resolution'))->toBeNull()
        ->and($report->getAttribute('internal_notes'))->toBeNull()
        ->and($report->getAttribute('resolved_at'))->toBeNull();
});

it('ignores polymorphic identities passed to saved search mass assignment', function (): void {
    $search = new SavedSearch([
        'name' => 'my search',
        'user_type' => 'App\\Models\\Admin',
        'user_id' => 'admin-1',
        'searchable_type' => 'App\\Models\\Order',
        'searchable_id' => 'order-1',
    ]);

    expect($search->name)->toBe('my search')
        ->and($search->getAttribute('user_type'))->toBeNull()
        ->and($search->getAttribute('user_id'))->toBeNull()
        ->and($search->getAttribute('searchable_type'))->toBeNull()
        ->and($search->getAttribute('searchable_id'))->toBeNull();
});

it('ignores the owning user passed to notification preference mass assignment', function (): void {
    $preference = new NotificationPreference([
        'channel' => 'email',
        'user_type' => 'App\\Models\\Admin',
        'user_id' => 'admin-1',
    ]);

    expect($preference->channel)->toBe('email')
        ->and($preference->getAttribute('user_type'))->toBeNull()
        ->and($preference->getAttribute('user_id'))->toBeNull();
});

it('transitions reports through an authorized action', function (): void {
    $reviewer = User::factory()->create();
    Gate::define('commerce-support.transitionReport', static fn (User $user, Report $report): bool => $user->is($reviewer));

    $report = new Report(['report_type' => 'spam', 'title' => 't']);
    $report->reportable()->associate($reviewer);
    $report->reporter()->associate($reviewer);
    $report->save();

    expect($report->status)->toBe(ReportStatus::Open)
        ->and($report->reported_at)->not->toBeNull();

    expect(app(TransitionReport::class)->execute((string) $report->getKey(), ReportStatus::Triaged, $reviewer, 'assigned for review'))->toBeTrue();

    $report->refresh();

    expect($report->status)->toBe(ReportStatus::Triaged)
        ->and($report->reviewed_by_type)->toBe($reviewer->getMorphClass())
        ->and($report->triaged_at)->not->toBeNull()
        ->and($report->resolution)->toBe('assigned for review');

    expect(app(TransitionReport::class)->execute((string) $report->getKey(), ReportStatus::Resolved, $reviewer, 'confirmed spam'))->toBeTrue();

    $report->refresh();

    expect($report->status)->toBe(ReportStatus::Resolved)
        ->and($report->resolution)->toBe('confirmed spam')
        ->and($report->resolved_at)->not->toBeNull();
});

it('rejects unauthorized review and preserves the first terminal transition', function (): void {
    $reviewer = User::factory()->create();
    $unauthorized = User::factory()->create();
    Gate::define('commerce-support.transitionReport', static fn (User $user, Report $report): bool => $user->is($reviewer));

    $report = new Report(['report_type' => 'spam']);
    $report->reportable()->associate($reviewer);
    $report->saveOrFail();
    $action = app(TransitionReport::class);
    $id = (string) $report->getKey();

    expect(fn () => $action->execute($id, ReportStatus::Resolved, $unauthorized))->toThrow(AuthorizationException::class)
        ->and($report->fresh()->status)->toBe(ReportStatus::Open);

    $action->execute($id, ReportStatus::Resolved, $reviewer, 'confirmed');
    $resolvedAt = $report->fresh()->resolved_at;
    expect($action->execute($id, ReportStatus::Resolved, $reviewer, 'changed'))->toBeTrue()
        ->and($report->fresh()->resolution)->toBe('confirmed')
        ->and($report->fresh()->resolved_at->equalTo($resolvedAt))->toBeTrue();

    expect(fn () => $action->execute($id, ReportStatus::Dismissed, $reviewer))->toThrow(DomainException::class);
});

it('reopens a report without erasing the original terminal timestamp', function (): void {
    $reviewer = User::factory()->create();
    Gate::define('commerce-support.transitionReport', static fn (User $user, Report $report): bool => $user->is($reviewer));

    $report = new Report(['report_type' => 'spam']);
    $report->reportable()->associate($reviewer);
    $report->saveOrFail();
    $action = app(TransitionReport::class);
    $id = (string) $report->getKey();
    $action->execute($id, ReportStatus::Dismissed, $reviewer, 'dismissed');
    expect($report->fresh()->reviewed_by_id)->toBe((string) $reviewer->getKey());
    $terminalAt = $report->fresh()->dismissed_at;

    $action->execute($id, ReportStatus::Open, $reviewer);

    expect($report->fresh()->status)->toBe(ReportStatus::Open)
        ->and($report->fresh()->dismissed_at->equalTo($terminalAt))->toBeTrue()
        ->and($report->fresh()->resolution)->toBeNull()
        ->and($report->fresh()->reviewed_by_id)->toBeNull()
        ->and($report->fresh()->reviewed_by_type)->toBeNull()
        ->and($report->fresh()->last_state_change_at)->not->toBeNull();
});

class HostWorkflowReport extends Report {}

it('uses the host report model for creation and authorized transitions', function (): void {
    app()->bind(Report::class, HostWorkflowReport::class);
    $reviewer = User::factory()->create();
    Gate::define('commerce-support.transitionReport', static fn (User $user, Report $report): bool => $user->is($reviewer) && $report instanceof HostWorkflowReport);

    $report = app(CreateReport::class)->execute($reviewer, $reviewer, ['report_type' => 'spam']);

    expect($report)->toBeInstanceOf(HostWorkflowReport::class)
        ->and(app(TransitionReport::class)->execute((string) $report->getKey(), ReportStatus::Triaged, $reviewer))->toBeTrue()
        ->and($report->fresh()->status)->toBe(ReportStatus::Triaged);
});

it('updates report content and actor associations only through the authorized writer', function (): void {
    $reviewer = User::factory()->create();
    $reporter = User::factory()->create();
    $outsider = User::factory()->create();
    Gate::define('commerce-support.updateReport', static fn (User $user, Report $report): bool => $user->is($reviewer));
    $report = app(CreateReport::class)->execute($reviewer, $reporter, ['report_type' => 'spam'], reporterFingerprint: 'fingerprint');
    $id = (string) $report->getKey();

    expect(fn () => app(UpdateReport::class)->execute($id, $outsider, $reporter, null, ['report_type' => 'other']))->toThrow(AuthorizationException::class);

    Gate::define('commerce-support.deleteReport', static fn (User $user, Report $report): bool => $user->is($reviewer));

    $updated = app(UpdateReport::class)->execute($id, $reviewer, $reporter, null, ['report_type' => 'other', 'status' => 'resolved']);

    expect($updated->status)->toBe(ReportStatus::Open)
        ->and($updated->report_type)->toBe('other')
        ->and($updated->reporter_id)->toBeNull()
        ->and($updated->reporter_type)->toBeNull()
        ->and($updated->reportable_id)->toBe((string) $reporter->getKey())
        ->and($updated->reporter_fingerprint)->toBe('fingerprint')
        ->and(app(DeleteReports::class)->execute([$id, mb_strtoupper($id), $id], $reviewer))->toBe(1)
        ->and(Report::query()->whereKey($id)->exists())->toBeFalse();
});

it('requires deletion authorization independently of review permission and rolls back a mixed batch', function (): void {
    $actor = User::factory()->create();
    $outsider = User::factory()->create();
    $first = app(CreateReport::class)->execute($actor, $actor, ['report_type' => 'spam']);
    $second = app(CreateReport::class)->execute($actor, $actor, ['report_type' => 'spam']);
    $ids = [(string) $first->getKey(), (string) $second->getKey()];
    sort($ids, SORT_STRING);

    Gate::define('commerce-support.transitionReport', static fn (User $user, Report $report): bool => true);
    Gate::define('commerce-support.updateReport', static fn (User $user, Report $report): bool => true);
    Gate::define('commerce-support.deleteReport', static fn (User $user, Report $report): bool => $user->is($actor) && (string) $report->getKey() === $ids[0]);

    $delete = app(DeleteReports::class);
    $deleting = 0;
    Event::listen('eloquent.deleting: ' . Report::class, static function () use (&$deleting): void {
        $deleting++;
    });

    expect(fn () => $delete->execute($ids, $outsider))->toThrow(AuthorizationException::class)
        ->and(fn () => $delete->execute(array_reverse($ids), $actor))->toThrow(AuthorizationException::class)
        ->and(fn () => $delete->execute($ids, new User))->toThrow(InvalidArgumentException::class)
        ->and(Report::query()->whereKey($ids)->count())->toBe(2)
        ->and($deleting)->toBe(0);

    Gate::define('commerce-support.deleteReport', static fn (User $user, Report $report): bool => $user->is($actor));

    expect($delete->execute($ids, $actor))->toBe(2);
});

it('serializes overlapping report deletion batches on PostgreSQL with persisted actors', function (): void {
    ExtractionRaceDatabase::run('commerce-support', function (ExtractionRaceDatabase $race): void {
        $migration = require dirname(__DIR__, 3) . '/packages/commerce-support/database/migrations/1970_01_01_000006_create_reports_table.php.stub';
        $migration->up();
        $permissions = require dirname(__DIR__, 3) . '/tests/database/migrations/fixtures/permissions/2099_01_01_000002_create_test_permissions.php';
        $permissions->up();

        $actor = User::factory()->create();
        $actor->setConnection($actor->getConnection()->getName());
        $actorId = (string) $actor->getKey();
        Gate::define('commerce-support.deleteReport', static fn (User $user, Report $report): bool => (string) $user->getKey() === $actorId);
        $create = app(CreateReport::class);
        $delete = app(DeleteReports::class);
        $first = $create->execute($actor, $actor, ['report_type' => 'spam']);
        $second = $create->execute($actor, $actor, ['report_type' => 'spam']);
        $third = $create->execute($actor, $actor, ['report_type' => 'spam']);
        $ids = [(string) $first->getKey(), (string) $second->getKey(), (string) $third->getKey()];

        expect(fn () => $race->onSecond(fn () => $delete->execute([$ids[0]], $actor)))->toThrow(InvalidArgumentException::class);

        $race->blocked(
            fn () => $delete->execute([$ids[1], $ids[0]], $actor),
            fn () => $delete->execute([$ids[2], $ids[1]], User::query()->findOrFail($actorId)),
        );
        expect(Report::query()->whereKey([$ids[0], $ids[1]])->exists())->toBeFalse()
            ->and(Report::query()->whereKey($ids[2])->exists())->toBeTrue();
        expect($race->onSecond(fn () => $delete->execute([$ids[2], $ids[1]], User::query()->findOrFail($actorId))))->toBe(1);
    });
});

it('avoids transactions for invalid ids and reads a single locked batch once', function (): void {
    $actor = User::factory()->create();
    $report = app(CreateReport::class)->execute($actor, $actor, ['report_type' => 'spam']);
    Gate::define('commerce-support.deleteReport', static fn (User $user, Report $record): bool => $user->is($actor));
    $delete = app(DeleteReports::class);
    $connection = $report->getConnection();
    $transactions = 0;
    Event::listen(TransactionBeginning::class, static function () use (&$transactions): void {
        $transactions++;
    });

    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        expect($delete->execute([], $actor))->toBe(0)
            ->and($delete->execute(['invalid'], $actor))->toBe(0)
            ->and($transactions)->toBe(0)
            ->and($connection->getQueryLog())->toBeEmpty();

        expect($delete->execute([(string) $report->getKey()], $actor))->toBe(1);
        $locked = array_filter($connection->getQueryLog(), static fn (array $query): bool => str_contains(mb_strtolower($query['query']), 'for update') && str_contains($query['query'], '"reports"'));
        expect($locked)->toHaveCount(1);
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }
});

it('authorizes every report across multiple chunks before firing deletion events', function (): void {
    $actor = User::factory()->create();
    $create = app(CreateReport::class);
    $ids = [];

    for ($index = 0; $index < 101; $index++) {
        $ids[] = (string) $create->execute($actor, $actor, ['report_type' => 'spam'])->getKey();
    }

    sort($ids, SORT_STRING);
    Gate::define('commerce-support.deleteReport', static fn (User $user, Report $report): bool => $user->is($actor) && (string) $report->getKey() !== $ids[100]);
    $deleting = 0;
    Event::listen('eloquent.deleting: ' . Report::class, static function () use (&$deleting): void {
        $deleting++;
    });

    $delete = app(DeleteReports::class);
    expect(fn () => $delete->execute(array_reverse($ids), $actor))->toThrow(AuthorizationException::class)
        ->and($deleting)->toBe(0)
        ->and(Report::query()->whereKey($ids)->count())->toBe(101);

    Gate::define('commerce-support.deleteReport', static fn (User $user, Report $report): bool => $user->is($actor));
    expect($delete->execute($ids, $actor))->toBe(101)
        ->and($deleting)->toBe(101)
        ->and(Report::query()->whereKey($ids)->exists())->toBeFalse();
});
