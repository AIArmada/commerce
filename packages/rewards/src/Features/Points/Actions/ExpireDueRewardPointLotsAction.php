<?php

declare(strict_types=1);

namespace AIArmada\Rewards\Features\Points\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Enums\RewardPointLotStatus;
use AIArmada\Rewards\Features\Points\Models\RewardPointLot;
use AIArmada\Rewards\Features\Points\Persistence\RewardPointLotScope;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;

final readonly class ExpireDueRewardPointLotsAction
{
    public function __construct(private ExpireRewardPointsAction $expire) {}

    /** @return array{movements: int, scopes: int} */
    public function handle(CarbonImmutable $at): array
    {
        $system = ! OwnerContext::hasOverride() && OwnerContext::resolve() === null;
        $movements = 0;
        $scopes = [];
        $accessible = [];
        $owners = [];

        RewardPointLot::query()
            ->where('status', RewardPointLotStatus::Open)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', $at)
            ->whereNull('expired_at')
            ->chunkById(200, function (Collection $lots) use ($system, $at, &$movements, &$scopes, &$accessible, &$owners): void {
                $groups = [];

                foreach ($lots as $lot) {
                    if (! $system) {
                        try {
                            RewardPointLotScope::assertAccessible([$lot], $accessible);
                        } catch (AuthorizationException) {
                            continue;
                        }
                    }

                    $bucketKey = serialize([$lot->recipient_type, $lot->recipient_id, $lot->family_key, $lot->unit]);
                    $ownerKey = serialize([$lot->owner_type, $lot->owner_id]);
                    $scopes[$bucketKey] = true;

                    $groups[$ownerKey]['owner'] = [$lot->owner_type, $lot->owner_id];
                    $groups[$ownerKey]['buckets'][$bucketKey] ??= [
                        'recipient_type' => (string) $lot->recipient_type,
                        'recipient_id' => (string) $lot->recipient_id,
                        'family_key' => (string) $lot->family_key,
                        'unit' => (string) $lot->unit,
                        'lot_ids' => [],
                    ];
                    $groups[$ownerKey]['buckets'][$bucketKey]['lot_ids'][] = (string) $lot->getKey();
                }

                foreach ($groups as $ownerKey => $group) {
                    $run = function () use ($group, $at): int {
                        $count = 0;

                        foreach ($group['buckets'] as $bucket) {
                            $count += count($this->expire->handle(
                                $bucket['recipient_type'],
                                $bucket['recipient_id'],
                                $bucket['family_key'],
                                $bucket['unit'],
                                $at,
                                lotIds: $bucket['lot_ids'],
                            ));
                        }

                        return $count;
                    };

                    if ($system) {
                        $owners[$ownerKey] ??= OwnerContext::fromTypeAndIdOrFail($group['owner'][0], $group['owner'][1]);
                        $movements += (int) OwnerContext::withOwner($owners[$ownerKey], $run);
                    } else {
                        $movements += $run();
                    }
                }
            });

        return ['movements' => $movements, 'scopes' => count($scopes)];
    }
}
