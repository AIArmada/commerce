---
title: Usage
---

# Usage

## Blocking a model

```php
use AIArmada\Moderation\Traits\HasBlocks;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Comment extends Model
{
    use HasBlocks;
    use HasUuids;
}

$comment->block(
    reason: 'spam',
    notes: 'Repeated link drops',
    blockedById: (string) $admin->getKey(),
    blockedByType: $admin::class,
);
```

Moderation target and actor morph references are stored in PostgreSQL UUID columns. Every blockable model, actionable model, and actor model must use UUID primary keys (for example via `HasUuids`); non-UUID identifiers and non-string key types are rejected before querying.

`block()` resolves the actor model safely when an ID and class name are provided. If neither actor field is passed, the block is still recorded. Partial, invalid, and nonexistent actor references are rejected. Morph-map aliases are resolved to their mapped model class before lookup.

Re-blocking an already-blocked model is idempotent: the existing active block is returned instead of stacking a duplicate row, and its expiry is extended when the new expiry is later. An indefinite block (no expiry) stays indefinite. Past-due active rows are ignored by the lookup, so blocking again after expiry creates a fresh block.

The reason must be a known `BlockReason` value; unknown strings throw an `InvalidArgumentException` instead of being recorded as `other`. Any date implementing `CarbonInterface` is accepted for the expiry and normalized to an immutable instance.

## Restricting actor types

`blockedByType` and `actionedByType` accept any `Model` subclass by default, and owner-scoped actors are validated against the current owner. Never forward request input as the type. When the host wants a hard boundary, list the permitted actor classes:

```php
'actors' => [
    'allowed_types' => [
        App\Models\Admin::class,
    ],
],
```

With a non-empty list, any other actor type throws an `InvalidArgumentException`, including when calling the concrete Actions directly.

## Recording a moderation action

```php
use AIArmada\Moderation\Enums\ModerationActionType;
use AIArmada\Moderation\Traits\HasModerationActions;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

final class Comment extends Model
{
    use HasModerationActions;
    use HasUuids;
}

$comment->recordModerationAction(
    type: ModerationActionType::Warn,
    reason: 'Review required',
    notes: 'Flagged by the keyword filter',
);
```

The reason is required and capped at 255 characters; optional notes (up to 10000 characters) and metadata (up to 50 entries and 65535 bytes encoded) ride along on the record.

### Action types

| Case | Value | Typical use |
| --- | --- | --- |
| `Warn` | `warn` | Soft warning without a block |
| `Mute` | `mute` | Temporary silence |
| `Suspend` | `suspend` | Temporary account restriction |
| `Ban` | `ban` | Permanent restriction |
| `LiftBlock` | `lift_block` | Record that a block was lifted |
| `Approve` | `approve` | Content or submission approved |
| `Reject` | `reject` | Content or submission rejected |
| `ChangesRequested` | `changes_requested` | Reviewer requested edits |
| `Cancelled` | `cancelled` | Moderation flow cancelled |
| `RevertedToDraft` | `reverted_to_draft` | Item returned to draft |
| `Reconsidered` | `reconsidered` | Prior decision reopened |
| `Remoderated` | `remoderated` | Item sent through moderation again |

`ModerationAction` is intentionally non-final so domain packages can extend the model when they need package-specific action surfaces.

## Working with queries

```php
use AIArmada\Moderation\Models\Block;

$activeBlocks = Block::query()->active()->get();
$expiredBlocks = Block::query()->expired()->get();
```

Expired blocks are excluded from `active()` queries as soon as `expires_at` passes, and the `expired()` scope includes both transitioned rows and past-due active rows. Enforcement is therefore correct without any sweep: `active()` is the only scope that gates access, and it is date-aware.

The `status` column is retained for display and audit purposes only. To transition past-due rows to `expired` in bulk, call the model directly:

```php
use AIArmada\Moderation\Enums\BlockStatus;
use AIArmada\Moderation\Models\Block;

Block::query()->active()->where('expires_at', '<=', now())->get()
    ->each(fn (Block $block) => $block->transitionTo(BlockStatus::Expired)->save());
```

Deleting a blockable subject expires its active blocks automatically via the `HasBlocks` trait's delete hook.

Run any bulk transition inside an explicit owner scope; do not rely on ambient web authentication.

```php
use Illuminate\Database\Eloquent\Model;

final class Comment extends Model
{
    use HasBlocks;
}

$visibleComments = Comment::query()->whereNotBlocked()->get();
```

## Owner-scoped models

When owner mode is enabled, set an owner context before creating or querying moderation records. The package validates owner-scoped targets and actors through `commerce-support` guards; use explicit global context for intentional global moderation. Models without owner scoping are intentionally blockable from any owner scope: a tenant blocks a shared identity without owning it.

## Lifting a block

```php
$block->transitionTo(BlockStatus::Lifted, at: CarbonImmutable::now(), liftedBy: $admin)->save();
```

Pass the lifting actor to record the `lifted_by` audit columns. Re-activating a lifted block clears the lift attribution. Deleting a blockable expires its active blocks from every owner scope in one transaction using a mass update, so `Block` model events do not fire for that cleanup.


## Account lifecycle

Use `ManageModerationActorLifecycleAction::snapshotForActor()` to stream action identifiers in bounded chunks through a callback, `detachActor()` to detach the actor, and `restoreActor()` to restore still-unassigned actor links under the exact owner context. `restoreActor()` accepts any iterable of identifiers, including the streamed snapshot chunks. Detachment preserves the action, target, and audit history. `DeleteModerationActionsForActionableAction` deletes history only for the validated target in that owner context; an optional configured model subclass preserves host model events.
