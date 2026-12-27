<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Moderation\Actions\DeleteModerationActionsForActionableAction;
use AIArmada\Moderation\Actions\ManageModerationActorLifecycleAction;
use AIArmada\Moderation\Actions\RecordModerationAction;
use AIArmada\Moderation\Enums\ModerationActionType;
use AIArmada\Moderation\Models\ModerationAction;

beforeEach(function (): void {
    $this->actionable = User::create([
        'name' => 'Actionable User',
        'email' => 'actionable-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $this->moderator = User::create([
        'name' => 'Moderator',
        'email' => 'moderator-action-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $this->action = ModerationAction::create([
        'actionable_type' => $this->actionable->getMorphClass(),
        'actionable_id' => $this->actionable->id,
        'actioned_by_type' => $this->moderator->getMorphClass(),
        'actioned_by_id' => $this->moderator->id,
        'type' => ModerationActionType::Warn,
        'reason' => 'Inappropriate behavior',
        'notes' => 'First warning',
        'metadata' => '{}',
    ]);
});

test('creates with minimal attributes', function (): void {
    $minimal = ModerationAction::create([
        'actionable_type' => $this->actionable->getMorphClass(),
        'actionable_id' => $this->actionable->id,
        'type' => ModerationActionType::Ban,
        'reason' => 'Permanent ban',
        'metadata' => '{}',
    ]);

    expect($minimal->id)->toBeUuid();
    expect($minimal->type->value)->toBe('ban');
    expect($minimal->reason)->toBe('Permanent ban');
    expect($minimal->actionable_type)->toBe($this->actionable->getMorphClass());
    expect($minimal->actionable_id)->toBe($this->actionable->id);
    expect($minimal->actionedBy)->toBeNull();
});

test('casts type enum correctly', function (): void {
    $fresh = ModerationAction::find($this->action->id);

    expect($fresh->type)->toBeInstanceOf(ModerationActionType::class);
    expect($fresh->type->value)->toBe('warn');
});

test('casts metadata as array', function (): void {
    $this->action->update(['metadata' => ['ip' => '192.168.1.1', 'automated' => false]]);
    $fresh = ModerationAction::find($this->action->id);

    expect($fresh->metadata)->toBeArray();
    expect($fresh->metadata['ip'])->toBe('192.168.1.1');
});

test('has morphTo actionable relationship', function (): void {
    expect($this->action->actionable)->toBeInstanceOf(User::class);
    expect($this->action->actionable->id)->toBe($this->actionable->id);
});

test('has morphTo actionedBy relationship', function (): void {
    expect($this->action->actionedBy)->toBeInstanceOf(User::class);
    expect($this->action->actionedBy->id)->toBe($this->moderator->id);
});

test('uses config-driven table name', function (): void {
    $originalPrefix = config('moderation.database.table_prefix');

    config()->set('moderation.database.table_prefix', 'custom_');
    config()->set('moderation.database.tables.moderation_actions', 'custom_actions');

    expect((new ModerationAction)->getTable())->toBe('custom_actions');

    config()->set('moderation.database.table_prefix', $originalPrefix);
    config()->set('moderation.database.tables.moderation_actions', $originalPrefix . 'actions');
});

test('filters moderation history by actionable identity', function (): void {
    expect(ModerationAction::query()->forActionable($this->actionable->getMorphClass(), (string) $this->actionable->getKey())->pluck('id')->all())
        ->toBe([$this->action->id])
        ->and(ModerationAction::query()->forActionable($this->moderator->getMorphClass(), (string) $this->moderator->getKey())->exists())
        ->toBeFalse();
});

test('preserves moderation history when the actor is detached and restored', function (): void {
    $lifecycle = app(ManageModerationActorLifecycleAction::class);
    $ids = [];
    $lifecycle->snapshotForActor($this->moderator, static function (array $batch) use (&$ids): void {
        $ids = [...$ids, ...$batch];
    });

    expect($ids)->toBe([$this->action->id]);

    $lifecycle->detachActor($this->moderator);

    expect($this->action->fresh()->actioned_by_id)->toBeNull()
        ->and($this->action->fresh()->reason)->toBe('Inappropriate behavior');

    $lifecycle->restoreActor($this->moderator, (static function () use ($ids): Generator {
        yield from $ids;
    })());
    $lifecycle->restoreActor($this->moderator, $ids);

    expect($this->action->fresh()->actioned_by_id)->toBe($this->moderator->id);

    $lifecycle->restoreActor($this->actionable, $ids);

    expect($this->action->fresh()->actioned_by_id)->toBe($this->moderator->id);
});

test('streams actor lifecycle snapshots in bounded chunks', function (): void {
    foreach (['Second warning', 'Third warning'] as $reason) {
        ModerationAction::create([
            'actionable_type' => $this->actionable->getMorphClass(),
            'actionable_id' => $this->actionable->id,
            'actioned_by_type' => $this->moderator->getMorphClass(),
            'actioned_by_id' => $this->moderator->id,
            'type' => ModerationActionType::Warn,
            'reason' => $reason,
            'metadata' => '{}',
        ]);
    }

    $chunks = [];
    app(ManageModerationActorLifecycleAction::class)->snapshotForActor($this->moderator, static function (array $ids) use (&$chunks): void {
        $chunks[] = $ids;
    }, 2);

    $streamed = array_merge(...$chunks);

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0])->toHaveCount(2)
        ->and($chunks[1])->toHaveCount(1)
        ->and($streamed)->toHaveCount(3)
        ->and($streamed)->toBe(ModerationAction::query()
        ->where('actioned_by_id', $this->moderator->id)
        ->orderBy('id')
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all());
});

test('deletes only moderation actions for the selected target', function (): void {
    app(DeleteModerationActionsForActionableAction::class)->execute($this->moderator);

    expect($this->action->fresh())->not->toBeNull();

    app(DeleteModerationActionsForActionableAction::class)->execute($this->actionable);

    expect($this->action->fresh())->toBeNull();
});

test('rejects an unrelated model in moderation writers', function (): void {
    expect(fn () => app(RecordModerationAction::class)->execute($this->actionable, ModerationActionType::Warn, 'Invalid model', modelClass: User::class))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(DeleteModerationActionsForActionableAction::class)->execute($this->actionable, User::class))
        ->toThrow(InvalidArgumentException::class)
        ->and($this->action->fresh())->not->toBeNull();
});

final class ConfiguredModerationAction extends ModerationAction {}

test('accepts a configured moderation model subclass', function (): void {
    $record = app(RecordModerationAction::class)->execute($this->actionable, ModerationActionType::Warn, 'Configured moderation', $this->moderator, modelClass: ConfiguredModerationAction::class);

    expect($record)->toBeInstanceOf(ConfiguredModerationAction::class)
        ->and($record->reason)->toBe('Configured moderation');

    app(DeleteModerationActionsForActionableAction::class)->execute($this->actionable, ConfiguredModerationAction::class);

    expect($record->fresh())->toBeNull();
});
