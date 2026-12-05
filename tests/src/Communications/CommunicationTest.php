<?php

declare(strict_types=1);

use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationEventSource;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Enums\DeliveryStatus;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationAttachment;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationContent;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationReference;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationThread;
use AIArmada\Communications\Features\Delivery\Models\CommunicationDelivery;
use AIArmada\Communications\Features\Delivery\Models\CommunicationEvent;
use AIArmada\Communications\Models\Communication;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'test-purpose',
        'status' => CommunicationStatus::Draft,
    ]);
    $this->communication->save();
});

test('creates a communication with minimal attributes', function (): void {
    expect($this->communication->id)->toBeUuid();
    expect($this->communication->direction)->toBeInstanceOf(CommunicationDirection::class);
    expect($this->communication->direction->value)->toBe('outbound');
    expect($this->communication->category->value)->toBe('transactional');
    expect($this->communication->priority->value)->toBe('normal');
    expect($this->communication->purpose)->toBe('test-purpose');
    expect($this->communication->status->value)->toBe('draft');
});

test('casts enum attributes correctly', function (): void {
    $comm = Communication::find($this->communication->id);

    expect($comm->direction)->toBeInstanceOf(CommunicationDirection::class);
    expect($comm->category)->toBeInstanceOf(CommunicationCategory::class);
    expect($comm->priority)->toBeInstanceOf(CommunicationPriority::class);
    expect($comm->status)->toBeInstanceOf(CommunicationStatus::class);
});

test('casts lifecycle timestamps as CarbonImmutable', function (): void {
    $comm = Communication::find($this->communication->id);

    $comm->forceFill([
        'scheduled_at' => '2026-06-20 12:00:00',
        'status' => CommunicationStatus::Scheduled,
    ])->save();

    $fresh = Communication::find($comm->id);
    expect($fresh->scheduled_at)->toBeInstanceOf(CarbonImmutable::class);
});

test('belongs to a batch', function (): void {
    $batch = (new CommunicationBatch)->forceFill([
        'name' => 'Test Batch',
        'purpose' => 'testing',
        'category' => 'transactional',
        'status' => 'pending',
        'requested_count' => 0,
    ]);
    $batch->save();

    $comm = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'batch-test',
        'status' => CommunicationStatus::Draft,
        'batch_id' => $batch->id,
    ]);
    $comm->save();

    expect($comm->batch)->toBeInstanceOf(CommunicationBatch::class);
    expect($comm->batch->id)->toBe($batch->id);
});

test('belongs to a thread', function (): void {
    $thread = (new CommunicationThread)->forceFill([
        'title' => 'Test Thread',
        'status' => 'open',
        'opened_at' => CarbonImmutable::now(),
    ]);
    $thread->save();

    $comm = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'thread-test',
        'status' => CommunicationStatus::Draft,
        'thread_id' => $thread->id,
    ]);
    $comm->save();

    expect($comm->thread)->toBeInstanceOf(CommunicationThread::class);
    expect($comm->thread->id)->toBe($thread->id);
});

test('has polymorphic subject relationship', function (): void {
    $comm = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'subject-test',
        'status' => CommunicationStatus::Draft,
        'subject_type' => Communication::class,
        'subject_id' => $this->communication->id,
    ]);
    $comm->save();

    expect($comm->subject)->toBeInstanceOf(Communication::class);
    expect($comm->subject->id)->toBe($this->communication->id);
});

test('has many deliveries', function (): void {
    $recipient = CommunicationRecipient::create([
        'communication_id' => $this->communication->id,
        'role' => 'to',
    ]);

    $delivery = (new CommunicationDelivery)->forceFill([
        'communication_id' => $this->communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ]);
    $delivery->save();

    expect($this->communication->deliveries)->toHaveCount(1);
    expect($this->communication->deliveries->first()->id)->toBe($delivery->id);
});

test('has many recipients', function (): void {
    $recipient = CommunicationRecipient::create([
        'communication_id' => $this->communication->id,
        'role' => 'to',
    ]);

    expect($this->communication->recipients)->toHaveCount(1);
    expect($this->communication->recipients->first()->id)->toBe($recipient->id);
});

test('has many contents', function (): void {
    $content = CommunicationContent::create([
        'communication_id' => $this->communication->id,
        'channel' => 'mail',
        'subject' => 'Test Subject',
        'content_text' => 'Test body content',
        'checksum' => md5('Test body content'),
        'rendered_at' => CarbonImmutable::now(),
    ]);

    expect($this->communication->contents)->toHaveCount(1);
    expect($this->communication->contents->first()->id)->toBe($content->id);
});

test('has many events', function (): void {
    $event = CommunicationEvent::create([
        'communication_id' => $this->communication->id,
        'source' => CommunicationEventSource::System,
        'event' => 'communication.created',
        'occurred_at' => CarbonImmutable::now(),
        'received_at' => CarbonImmutable::now(),
    ]);

    expect($this->communication->events)->toHaveCount(1);
    expect($this->communication->events->first()->id)->toBe($event->id);
});

test('has many references', function (): void {
    $reference = (new CommunicationReference)->forceFill([
        'communication_id' => $this->communication->id,
        'reference_type' => 'order',
        'reference_id' => 'ORD-001',
    ]);
    $reference->save();

    expect($this->communication->references)->toHaveCount(1);
    expect($this->communication->references->first()->id)->toBe($reference->id);
});

test('has many attachments', function (): void {
    $attachment = CommunicationAttachment::create([
        'communication_id' => $this->communication->id,
        'filename' => 'test.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 1024,
    ]);

    expect($this->communication->attachments)->toHaveCount(1);
    expect($this->communication->attachments->first()->id)->toBe($attachment->id);
});

test('can have parent-child relationship', function (): void {
    $child = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'child-test',
        'status' => CommunicationStatus::Draft,
        'parent_id' => $this->communication->id,
    ]);
    $child->save();

    expect($child->parent)->toBeInstanceOf(Communication::class);
    expect($child->parent->id)->toBe($this->communication->id);
    expect($this->communication->children)->toHaveCount(1);
    expect($this->communication->children->first()->id)->toBe($child->id);
});

test('status transitions store timestamp', function (): void {
    $comm = Communication::find($this->communication->id);

    $comm->forceFill(['status' => CommunicationStatus::Completed, 'completed_at' => CarbonImmutable::now()])->save();
    $fresh = Communication::find($comm->id);
    expect($fresh->status->value)->toBe('completed');
    expect($fresh->completed_at)->toBeInstanceOf(CarbonImmutable::class);

    $comm->forceFill(['status' => CommunicationStatus::Failed, 'failed_at' => CarbonImmutable::now()])->save();
    $fresh = Communication::find($comm->id);
    expect($fresh->status->value)->toBe('failed');
    expect($fresh->failed_at)->toBeInstanceOf(CarbonImmutable::class);

    $comm->forceFill(['status' => CommunicationStatus::Cancelled, 'cancelled_at' => CarbonImmutable::now()])->save();
    $fresh = Communication::find($comm->id);
    expect($fresh->status->value)->toBe('cancelled');
    expect($fresh->cancelled_at)->toBeInstanceOf(CarbonImmutable::class);
});

test('cascade delete removes related deliveries', function (): void {
    $recipient = CommunicationRecipient::create([
        'communication_id' => $this->communication->id,
        'role' => 'to',
    ]);

    (new CommunicationDelivery)->forceFill([
        'communication_id' => $this->communication->id,
        'recipient_id' => $recipient->id,
        'channel' => 'mail',
        'provider' => 'array',
        'status' => DeliveryStatus::Pending,
        'attempt_count' => 0,
        'max_attempts' => 3,
    ])->save();

    expect(CommunicationDelivery::query()->count())->toBe(1);

    $this->communication->delete();

    expect(CommunicationDelivery::query()->count())->toBe(0);
});

test('cascade delete removes related recipients and contents and events', function (): void {
    CommunicationRecipient::create(['communication_id' => $this->communication->id, 'role' => 'to']);
    CommunicationContent::create([
        'communication_id' => $this->communication->id,
        'channel' => 'mail',
        'subject' => 'S',
        'content_text' => 'B',
        'checksum' => md5('B'),
        'rendered_at' => CarbonImmutable::now(),
    ]);
    CommunicationEvent::create([
        'communication_id' => $this->communication->id,
        'source' => CommunicationEventSource::System,
        'event' => 'test',
        'occurred_at' => CarbonImmutable::now(),
        'received_at' => CarbonImmutable::now(),
    ]);

    $this->communication->delete();

    expect(CommunicationRecipient::query()->count())->toBe(0);
    expect(CommunicationContent::query()->count())->toBe(0);
    expect(CommunicationEvent::query()->count())->toBe(0);
});

test('stores and retrieves metadata', function (): void {
    $metadata = ['source' => 'api', 'version' => 1, 'tags' => ['welcome']];

    $this->communication->update(['metadata' => $metadata]);
    $fresh = Communication::find($this->communication->id);

    expect($fresh->metadata)->toEqual($metadata);
    expect($fresh->metadata['source'])->toBe('api');
});
