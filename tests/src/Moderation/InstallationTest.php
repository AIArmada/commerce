<?php

declare(strict_types=1);

use AIArmada\Moderation\Actions\BlockEntityAction;
use AIArmada\Moderation\Actions\RecordModerationAction;
use AIArmada\Moderation\Models\Block;
use AIArmada\Moderation\Models\ModerationAction;
use AIArmada\Moderation\ModerationServiceProvider;
use Illuminate\Support\Facades\Schema;

test('registers the package and loads its default configuration', function (): void {
    $providers = app()->getLoadedProviders();

    expect(isset($providers[ModerationServiceProvider::class]))->toBeTrue();

    expect(config('moderation.database.table_prefix'))->toBe('moderation_');
    expect(config('moderation.database.tables.blocks'))->toBe('moderation_blocks');
    expect(config('moderation.database.tables.moderation_actions'))->toBe('moderation_actions');
    expect(config('moderation.owner.enabled'))->toBeTrue();
    expect(config('moderation.defaults.block_duration_days'))->toBe(30);
});

test('creates owner-scoped tables with required indexes and UUID morph columns', function (): void {
    expect(Schema::hasTable('moderation_blocks'))->toBeTrue('Expected moderation_blocks table to exist');
    expect(Schema::hasTable('moderation_actions'))->toBeTrue('Expected moderation_actions table to exist');
    expect(Schema::hasColumns('moderation_blocks', ['owner_type', 'owner_id']))->toBeTrue();
    expect(Schema::hasColumns('moderation_actions', ['owner_type', 'owner_id']))->toBeTrue();

    $indexes = collect(Schema::getIndexes('moderation_blocks'))
        ->map(static fn (array $index): array => $index['columns'])
        ->all();

    expect($indexes)->toContain(['blockable_type', 'blockable_id', 'status']);

    $column = collect(Schema::getColumns('moderation_blocks'))
        ->firstWhere('name', 'blockable_id');

    expect($column)->not->toBeNull()
        ->and((string) $column['type_name'])->toBe('uuid');
});

test('models use configured tables and UUID primary keys', function (): void {
    expect((new Block)->getTable())->toBe('moderation_blocks');
    expect((new ModerationAction)->getTable())->toBe('moderation_actions');

    $block = new Block;
    expect($block->getKeyType())->toBe('string');
    expect($block->getIncrementing())->toBeFalse();

    $action = new ModerationAction;
    expect($action->getKeyType())->toBe('string');
    expect($action->getIncrementing())->toBeFalse();
});

test('service container registers actions as singletons', function (): void {
    expect(app(BlockEntityAction::class))->toBeInstanceOf(BlockEntityAction::class);
    expect(app(RecordModerationAction::class))->toBeInstanceOf(RecordModerationAction::class);

    expect(app(BlockEntityAction::class))->toBe(app(BlockEntityAction::class));
    expect(app(RecordModerationAction::class))->toBe(app(RecordModerationAction::class));
});
