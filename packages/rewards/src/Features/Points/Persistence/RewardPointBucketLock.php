<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Persistence;

use AIArmada\Rewards\Features\Points\Models\RewardPointBucket;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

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
            ->first();

        if ($existing instanceof RewardPointBucket) {
            return RewardPointBucket::query()->where('owner_scope', $ownerScope)->whereKey($existing->getKey())->lockForUpdate()->firstOrFail();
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
            implode('|', [$left['recipient_type'], $left['recipient_id'], $left['family_key'], $left['unit']]),
            implode('|', [$right['recipient_type'], $right['recipient_id'], $right['family_key'], $right['unit']]),
        ));

        $seen = [];

        foreach ($sorted as $key) {
            $signature = implode('|', [$key['recipient_type'], $key['recipient_id'], $key['family_key'], $key['unit']]);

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

        $first = (int) $bucket->seq + 1;

        $bucket->forceFill(['seq' => (int) $bucket->seq + $count])->save();

        return $first;
    }

    public static function addCredited(RewardPointBucket $bucket, int $points): void
    {
        $bucket->forceFill(['credited_points' => (int) $bucket->credited_points + $points])->save();
    }
}
