<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\CanonicalJson;
use AIArmada\Communications\Enums\CommunicationCategory;
use AIArmada\Communications\Enums\CommunicationDirection;
use AIArmada\Communications\Enums\CommunicationPriority;
use AIArmada\Communications\Enums\CommunicationStatus;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationBatch;
use AIArmada\Communications\Models\Communication;

beforeEach(function (): void {
    $this->batch = (new CommunicationBatch)->forceFill([
        'name' => 'Campaign Batch',
        'purpose' => 'marketing-campaign',
        'category' => 'marketing',
        'status' => 'pending',
        'requested_count' => 100,
        'planned_count' => 0,
        'queued_count' => 0,
        'completed_count' => 0,
        'failed_count' => 0,
    ]);
    $this->batch->save();
});

test('persists batch attributes and defaults', function (): void {
    $this->batch->refresh();

    expect($this->batch->id)->toBeUuid();
    expect($this->batch->name)->toBe('Campaign Batch');
    expect($this->batch->purpose)->toBe('marketing-campaign');
    expect($this->batch->category)->toBe('marketing');
    expect($this->batch->status)->toBe('pending');
    expect($this->batch->requested_count)->toBe(100);
    expect($this->batch->planned_count)->toBe(0);
    expect($this->batch->queued_count)->toBe(0);
    expect($this->batch->completed_count)->toBe(0);
    expect($this->batch->failed_count)->toBe(0);
    expect($this->batch->scheduled_at)->toBeNull();
    expect($this->batch->started_at)->toBeNull();
    expect($this->batch->completed_at)->toBeNull();
    expect($this->batch->cancelled_at)->toBeNull();
    expect($this->batch->failed_at)->toBeNull();
    expect($this->batch->expires_at)->toBeNull();
});

test('relates communications and cascade deletes them', function (): void {
    $communication = (new Communication)->forceFill([
        'direction' => CommunicationDirection::Outbound,
        'category' => CommunicationCategory::Transactional,
        'priority' => CommunicationPriority::Normal,
        'purpose' => 'cascade-test',
        'status' => CommunicationStatus::Draft,
        'batch_id' => $this->batch->id,
    ]);
    $communication->save();

    expect($this->batch->communications->modelKeys())->toBe([$communication->id]);
    expect(Communication::query()->count())->toBe(1);

    $this->batch->delete();

    expect(Communication::query()->count())->toBe(0);
});

test('stores metadata as array', function (): void {
    $this->batch->update(['metadata' => ['campaign_id' => 'CAM-123', 'segment' => 'new-users']]);
    $fresh = CommunicationBatch::find($this->batch->id);

    expect(CanonicalJson::normalize($fresh->metadata))->toBe(CanonicalJson::normalize(['campaign_id' => 'CAM-123', 'segment' => 'new-users']));
});
