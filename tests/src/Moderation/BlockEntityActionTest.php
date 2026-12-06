<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Moderation\Actions\BlockEntityAction;
use AIArmada\Moderation\Enums\BlockReason;
use AIArmada\Moderation\Enums\BlockStatus;
use AIArmada\Moderation\Models\Block;

beforeEach(function (): void {
    config()->set('moderation.owner.enabled', false);

    $this->blockable = User::create([
        'name' => 'Blockable User',
        'email' => 'blockable-action-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $this->moderator = User::create([
        'name' => 'Moderator',
        'email' => 'moderator-action-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $this->action = app(BlockEntityAction::class);
});

test('creates a block record via the action', function (): void {
    $block = $this->action->execute(
        blockable: $this->blockable,
        blockedBy: $this->moderator,
        reason: BlockReason::Harassment,
        notes: 'Repeated harassment in comments',
        metadata: ['source' => 'automated', 'confidence' => 0.95],
    );

    $block = Block::findOrFail($block->id);

    expect($block)->toBeInstanceOf(Block::class);
    expect($block->blockable_id)->toBe($this->blockable->id);
    expect($block->blocked_by_id)->toBe($this->moderator->id);
    expect($block->reason->value)->toBe('harassment');
    expect($block->status)->toBe(BlockStatus::Active);
    expect($block->notes)->toBe('Repeated harassment in comments');
    expect($block->metadata)->toBe(['source' => 'automated', 'confidence' => 0.95]);
});

test('uses configured expiry and defaults when optional arguments are omitted', function (): void {
    config()->set('moderation.defaults.block_duration_days', 7);
    $this->freezeTime();

    $block = $this->action->execute(
        blockable: $this->blockable,
        metadata: [],
    );

    expect($block->reason)->toBe(BlockReason::Other);
    expect($block->blocked_by_type)->toBeNull();
    expect($block->blocked_by_id)->toBeNull();
    expect($block->expires_at->toDateTimeString())->toBe(now()->addDays(7)->toDateTimeString());
});
