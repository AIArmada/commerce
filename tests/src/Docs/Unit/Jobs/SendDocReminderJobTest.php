<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Docs\Features\Delivery\Actions\DeliverDocReminders;
use AIArmada\Docs\Features\Delivery\Actions\DocEmailService;
use AIArmada\Docs\Features\Delivery\EntryPoints\Jobs\SendDocReminderJob;
use AIArmada\Docs\Features\Delivery\Models\DocEmail;
use AIArmada\Docs\Features\Delivery\Models\DocEmailTemplate;
use AIArmada\Docs\Features\Delivery\Queries\DueDocReminders;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Sent;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Mail::fake();
});

test('prevents overlapping fan-out and per-owner reminder batches', function (): void {
    $fanOut = new SendDocReminderJob;
    $ownerA = new SendDocReminderJob(ownerType: 'App\\Models\\User', ownerId: 'a', ownerBatch: true);
    $ownerB = new SendDocReminderJob(ownerType: 'App\\Models\\User', ownerId: 'b', ownerBatch: true);
    $doc = new SendDocReminderJob(docId: '01a224a5-cc50-705e-afb0-fc519654e380');

    expect($fanOut)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($fanOut->uniqueId())->not->toBe($ownerA->uniqueId())
        ->and($ownerA->uniqueId())->not->toBe($ownerB->uniqueId())
        ->and($ownerA->uniqueId())->not->toBe($doc->uniqueId())
        ->and($doc->uniqueId())->toBe((new SendDocReminderJob(docId: '01a224a5-cc50-705e-afb0-fc519654e380'))->uniqueId());
});

test('overdue scheduled reminders retain the recipient name', function (): void {
    Queue::fake();

    $doc = Doc::factory()->create([
        'status' => Overdue::class,
        'due_date' => now()->subDays(2),
        'customer_data' => ['email' => 'named@example.test', 'name' => 'Named Recipient'],
    ]);

    $email = app(DocEmailService::class)->sendScheduledReminder(
        (string) $doc->getKey(),
        1,
        true,
        app(DueDocReminders::class),
    );

    expect($email?->recipient_name)->toBe('Named Recipient');
});

test('explicit reminder templates resolve without requiring the send trigger', function (): void {
    Queue::fake();

    $template = DocEmailTemplate::query()->create([
        'name' => 'Explicit reminder',
        'slug' => 'explicit-reminder',
        'doc_type' => 'invoice',
        'trigger' => 'reminder',
        'subject' => 'Explicit reminder subject',
        'body' => 'Explicit reminder body',
        'is_active' => true,
    ]);

    $doc = Doc::factory()->create(['doc_type' => 'invoice']);

    $emailId = app(DocEmailService::class)->sendTo(
        docId: (string) $doc->getKey(),
        recipientEmail: 'explicit@example.test',
        recipientName: 'Explicit Recipient',
        templateId: (string) $template->getKey(),
    );

    $email = DocEmail::query()->findOrFail($emailId);

    expect($email->doc_email_template_id)->toBe($template->getKey())
        ->and($email->subject)->toBe('Explicit reminder subject')
        ->and($email->recipient_name)->toBe('Explicit Recipient');
});

test('sends reminder for specific doc', function (): void {
    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'customer_data' => ['email' => 'test@example.com'],
    ]);

    $job = new SendDocReminderJob($doc->id);
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails)->toHaveCount(1)
        ->and($doc->emails->first()->recipient_email)->toBe('test@example.com');
});

test('logs warning if doc not found for specific reminder', function (): void {
    Log::shouldReceive('warning')->once();

    $job = new SendDocReminderJob('invalid-id');
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));
});

test('sends reminders for upcoming due docs', function (): void {
    $dueDate = now()->addDays(3);
    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => $dueDate,
        'customer_data' => ['email' => 'upcoming@example.com', 'name' => 'John Doe'],
    ]);

    $pastDue = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->subDay(),
        'customer_data' => ['email' => 'pastdue@example.com'],
    ]);

    Doc::factory()->create(['status' => Paid::class, 'due_date' => $dueDate, 'customer_data' => ['email' => 'paid@example.com']]);
    Doc::factory()->create(['status' => Sent::class, 'due_date' => now()->addDays(4), 'customer_data' => ['email' => 'notyet@example.com']]);

    $job = new SendDocReminderJob(daysBeforeDue: 3);
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails)->toHaveCount(1)
        ->and($doc->emails->first()->recipient_email)->toBe('upcoming@example.com')
        ->and($pastDue->emails()->count())->toBe(0);
});

test('sends reminders for overdue docs', function (): void {
    $overdueDate = now()->subDays(1);
    $doc = Doc::factory()->create([
        'status' => Overdue::class,
        'due_date' => $overdueDate,
        'customer_data' => ['email' => 'overdue@example.com'],
    ]);

    Doc::factory()->create(['status' => Paid::class, 'due_date' => $overdueDate, 'customer_data' => ['email' => 'paid@example.com']]);

    $job = new SendDocReminderJob(daysAfterOverdue: 1);
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails)->toHaveCount(1)
        ->and($doc->emails->first()->recipient_email)->toBe('overdue@example.com');
});

test('owner fan-out fails fast on malformed owner tuple rows', function (): void {
    config()->set('docs.owner.enabled', true);

    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'tuple-malformed@example.com'],
    ]);

    DB::table($doc->getTable())
        ->where('id', $doc->getKey())
        ->update([
            'owner_type' => 'App\\Models\\User',
            'owner_id' => null,
        ]);

    $job = new SendDocReminderJob;

    expect(fn (): mixed => $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class)))
        ->toThrow(InvalidArgumentException::class, 'Owner type and owner id must both be present or both be null.');
});

test('global owner batch does not recursively fan out', function (): void {
    config()->set('docs.owner.enabled', true);
    config()->set('docs.email.queue_enabled', true);
    Queue::fake();

    $doc = OwnerContext::withOwner(null, fn (): Doc => Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'global@example.test'],
    ]));

    $job = new SendDocReminderJob;
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    Queue::assertPushed(SendDocReminderJob::class, 1);
    $batch = new SendDocReminderJob(ownerBatch: true);
    $batch->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    Queue::assertPushed(SendDocReminderJob::class, 1);
    expect(OwnerContext::withOwner(null, fn (): int => $doc->emails()->count()))->toBe(1);
});

test('malformed customer contact data does not interrupt reminder batches', function (): void {
    Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => ['invalid']],
    ]);

    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDays(2),
        'customer_data' => ['email' => 'valid@example.com', 'name' => ['invalid']],
    ]);

    $job = new SendDocReminderJob;
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails()->count())->toBe(1);
});

test('scheduled reminders never substitute an ordinary send template for a missing reminder template', function (): void {
    DocEmailTemplate::query()->create([
        'name' => 'Ordinary send',
        'slug' => 'ordinary-send',
        'doc_type' => 'invoice',
        'trigger' => 'send',
        'subject' => 'Ordinary send subject',
        'body' => 'Ordinary send body',
        'is_active' => true,
    ]);

    $upcoming = Doc::factory()->create([
        'doc_type' => 'invoice',
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'upcoming@example.com'],
    ]);
    $overdue = Doc::factory()->create([
        'doc_type' => 'invoice',
        'status' => Overdue::class,
        'due_date' => now()->subDays(2),
        'customer_data' => ['email' => 'overdue@example.com'],
    ]);

    (new SendDocReminderJob)->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    foreach ([$upcoming, $overdue] as $doc) {
        $email = $doc->emails()->sole();

        expect($email->doc_email_template_id)->toBeNull()
            ->and($email->subject)->not->toBe('Ordinary send subject');
    }
});

test('scheduled reminder reservation rechecks eligibility and does not duplicate email records', function (): void {
    Queue::fake();
    config()->set('docs.email.queue_enabled', true);

    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'original@example.com'],
    ]);
    $queries = app(DueDocReminders::class);
    $service = app(DocEmailService::class);
    $id = (string) $doc->getKey();

    expect($queries->dueSoon(3)->modelKeys())->toContain($id);
    $doc->update(['customer_data' => ['email' => 'changed@example.com']]);

    expect($service->sendScheduledReminder($id, 3, false, $queries)?->recipient_email)->toBe('changed@example.com')
        ->and($service->sendScheduledReminder($id, 3, false, $queries))->toBeNull()
        ->and($doc->emails()->count())->toBe(1);

    $paid = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'paid@example.com'],
    ]);
    $paid->update(['status' => Paid::class]);

    expect($service->sendScheduledReminder((string) $paid->getKey(), 3, false, $queries))->toBeNull()
        ->and($paid->emails()->count())->toBe(0);
});

test('invalid recipients cannot starve later scheduled reminders', function (): void {
    Queue::fake();
    config()->set('docs.email.queue_enabled', true);

    Doc::factory()->count(500)->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'invalid'],
    ]);

    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDays(2),
        'customer_data' => ['email' => 'reachable@example.com'],
    ]);

    (new SendDocReminderJob)->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails()->sole()->recipient_email)->toBe('reachable@example.com');
});

test('manual reminders do not suppress subsequent scheduled reminders', function (): void {
    Queue::fake();
    config()->set('docs.email.queue_enabled', true);

    $doc = Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'manual@example.com'],
    ]);

    (new SendDocReminderJob($doc->id))->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails()->sole()->metadata['reminder_type'])->toBe('manual');

    $doc->update(['status' => Overdue::class, 'due_date' => now()->subDays(2)]);

    (new SendDocReminderJob)->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails()->count())->toBe(2)
        ->and($doc->emails()->where('metadata->reminder_type', 'overdue')->count())->toBe(1);
});

test('manual reminders skip paid documents', function (): void {
    $doc = Doc::factory()->create([
        'status' => Paid::class,
        'customer_data' => ['email' => 'paid@example.com'],
    ]);

    (new SendDocReminderJob($doc->id))->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));

    expect($doc->emails()->count())->toBe(0);
});

test('manual reminders retain the dispatching owner across queue boundaries', function (): void {
    config(['docs.owner.enabled' => true, 'docs.owner.auto_assign_on_create' => true, 'docs.email.queue_enabled' => true]);
    Queue::fake();
    $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => bcrypt('password')]);
    $doc = OwnerContext::withOwner($owner, fn () => Doc::factory()->create([
        'status' => Sent::class,
        'due_date' => now()->addDay(),
        'customer_data' => ['email' => 'manual@example.test'],
    ]));

    $job = OwnerContext::withOwner($owner, fn () => new SendDocReminderJob($doc->id));
    $global = OwnerContext::withOwner(null, fn () => new SendDocReminderJob($doc->id));
    expect($job->uniqueId())->not->toBe($global->uniqueId());
    $global->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));
    expect(OwnerContext::withOwner($owner, fn () => $doc->emails()->count()))->toBe(0);
    $job->handle(app(DeliverDocReminders::class), app(DueDocReminders::class));
    expect(OwnerContext::withOwner($owner, fn () => $doc->emails()->count()))->toBe(1);
});
