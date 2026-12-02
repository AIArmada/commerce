<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Persistence;

use AIArmada\Rewards\Features\Points\Models\RewardPointBucket;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Serialization for one recipient + family + unit point bucket.
 *
 * Every lot writer locks this row before allocating sequences or touching
 * lots, so a concurrent first credit cannot mint duplicate seq 1, overflow
 * checks are O(1), and balances no longer need full-history row locks. The
 * counters are reconciled from immutable lots when the bucket is first
 * created and advanced in the same transaction as each new lot.
 */
final class RewardPointBucketLock
{
    public static function lock(
        string $recipientType,
        string $recipientId,
        string $familyKey,
        string $unit,
    ): RewardPointBucket {
        $ownerScope = RewardPointLotScope::currentOwnerScope();
        $existing = RewardPointBucket::query()
            ->where('owner_scope', $ownerScope)
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('unit', $unit)
            ->lockForUpdate()
            ->first();

        if ($existing instanceof RewardPointBucket) {
            return $existing;
        }

        $credited = (int) RewardPointLot::query()
            ->where('owner_scope', $ownerScope)
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('unit', $unit)
            ->sum('credited_points');

        $seq = (int) (RewardPointLot::query()
            ->where('owner_scope', $ownerScope)
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('unit', $unit)
            ->max('seq') ?? 0);

        $now = CarbonImmutable::now('UTC');

        RewardPointBucket::query()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'owner_scope' => $ownerScope,
            'recipient_type' => $recipientType,
            'recipient_id' => $recipientId,
            'family_key' => $familyKey,
            'unit' => $unit,
            'credited_points' => $credited,
            'seq' => $seq,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return RewardPointBucket::query()
            ->where('owner_scope', $ownerScope)
            ->where('recipient_type', $recipientType)
            ->where('recipient_id', $recipientId)
            ->where('family_key', $familyKey)
            ->where('unit', $unit)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Lock several buckets in a stable order. Keys are the four-tuple
     * recipient/family/unit values that identify a bucket.
     *
     * @param  list<array{recipient_type: string, recipient_id: string, family_key: string, unit: string}>  $keys
     */
    public static function lockMany(array $keys): void
    {
        $sorted = $keys;

        usort($sorted, static fn (array $left, array $right): int => strcmp(
            serialize([$left['recipient_type'], $left['recipient_id'], $left['family_key'], $left['unit']]),
            serialize([$right['recipient_type'], $right['recipient_id'], $right['family_key'], $right['unit']]),
        ));

        $seen = [];

        foreach ($sorted as $key) {
            $signature = serialize([$key['recipient_type'], $key['recipient_id'], $key['family_key'], $key['unit']]);

            if (isset($seen[$signature])) {
                continue;
            }

            $seen[$signature] = true;

            self::lock($key['recipient_type'], $key['recipient_id'], $key['family_key'], $key['unit']);
        }
    }

    public static function allocateSequences(RewardPointBucket $bucket, int $count): int
    {
        if ($count < 1) {
            throw new InvalidArgumentException('Bucket sequence allocation requires a positive count.');
        }

        if ($bucket->seq > PHP_INT_MAX - $count) {
            throw new InvalidArgumentException('Bucket sequence allocation would overflow.');
        }

        $first = $bucket->seq + 1;

        if (! $bucket->forceFill(['seq' => $bucket->seq + $count])->save()) {
            throw new RuntimeException('Point bucket sequence allocation was cancelled.');
        }

        return $first;
    }

    public static function addCredited(RewardPointBucket $bucket, int $points): void
    {
        if ($points < 1 || $bucket->credited_points > PHP_INT_MAX - $points) {
            throw new InvalidArgumentException('Bucket credited points must be positive and within the integer range.');
        }

        if (! $bucket->forceFill(['credited_points' => $bucket->credited_points + $points])->save()) {
            throw new RuntimeException('Point bucket credit update was cancelled.');
        }
    }
}
