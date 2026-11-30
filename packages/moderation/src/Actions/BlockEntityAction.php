<?php

declare(strict_types=1);

namespace AIArmada\Moderation\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Moderation\Enums\BlockReason;
use AIArmada\Moderation\Enums\BlockStatus;
use AIArmada\Moderation\Models\Block;
use AIArmada\Moderation\Support\ModerationModelGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

final readonly class BlockEntityAction
{
    public function __construct(private ModerationModelGuard $guard) {}

    /** @param array<array-key, mixed>|null $metadata */
    public function execute(
        Model $blockable,
        ?Model $blockedBy = null,
        ?BlockReason $reason = null,
        ?string $notes = null,
        ?CarbonImmutable $expiresAt = null,
        ?array $metadata = null,
    ): Block {
        $reason ??= BlockReason::Other;
        $expiresAt ??= CarbonImmutable::now()->addDays(
            (int) config('moderation.defaults.block_duration_days', 30),
        );

        $this->guard->validateTarget($blockable);

        if ($blockedBy !== null) {
            $this->guard->validateActor($blockedBy);
        }

        $connection = (new Block)->getConnection();

        if ($blockable->getConnection() !== $connection) {
            throw new LogicException('Blocking requires a shared database connection with the target.');
        }

        $this->guard->validatePayload($notes, $metadata);

        return $connection->transaction(function () use ($blockable, $blockedBy, $reason, $notes, $expiresAt, $metadata): Block {
            $blockable->newQuery()->whereKey($blockable->getKey())->lockForUpdate()->firstOrFail();

            if ($expiresAt->lessThanOrEqualTo(CarbonImmutable::now())) {
                throw new InvalidArgumentException('Block expiry must be in the future.');
            }

            $existing = OwnerScopeOverride::withoutIncludeGlobal(fn (): ?Block => Block::query()
                ->where('blockable_type', $blockable->getMorphClass())
                ->where('blockable_id', $blockable->getKey())
                ->where('status', BlockStatus::Active)
                ->where(function (Builder $query): void {
                    $query->whereNull('expires_at')
                        ->orWhere('expires_at', '>', CarbonImmutable::now());
                })
                ->lockForUpdate()
                ->first());

            if ($existing instanceof Block) {
                if ($existing->expires_at !== null && $expiresAt->greaterThan($existing->expires_at)) {
                    if (! $existing->forceFill(['expires_at' => $expiresAt])->save()) {
                        throw new RuntimeException('The moderation block extension was cancelled.');
                    }
                }

                return $existing;
            }

            $block = new Block([
                'blockable_type' => $blockable->getMorphClass(),
                'blockable_id' => $blockable->getKey(),
                'blocked_by_type' => $blockedBy?->getMorphClass(),
                'blocked_by_id' => $blockedBy?->getKey(),
                'reason' => $reason,
                'notes' => $notes,
                'metadata' => $metadata,
            ]);
            $block->forceFill(['expires_at' => $expiresAt]);

            $block->transitionTo(BlockStatus::Active);
            if (! $block->save()) {
                throw new RuntimeException('The moderation block creation was cancelled.');
            }

            return $block;
        });
    }
}
