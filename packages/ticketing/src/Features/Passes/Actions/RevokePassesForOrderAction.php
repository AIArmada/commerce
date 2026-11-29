<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\Ticketing\Features\Passes\Models\Pass;

final readonly class RevokePassesForOrderAction
{
    private const array REVOCABLE_STATUSES = ['issued', 'activated', 'used', 'cancelled'];

    public function __construct(private RevokePassAction $revokePass) {}

    public function handle(string $orderId, ?string $reason = null): int
    {
        return (new Pass)->getConnection()->transaction(function () use ($orderId, $reason): int {
            $passIds = Pass::query()
                ->forOwner(includeGlobal: false)
                ->where('metadata->order_id', $orderId)
                ->whereIn('status', self::REVOCABLE_STATUSES)
                ->orderBy('id')
                ->pluck('id');

            $revoked = 0;

            foreach ($passIds as $passId) {
                $pass = Pass::query()
                    ->forOwner(includeGlobal: false)
                    ->whereKey($passId)
                    ->whereIn('status', self::REVOCABLE_STATUSES)
                    ->lockForUpdate()
                    ->first();

                if (! $pass instanceof Pass) {
                    continue;
                }

                $this->revokePass->handle($pass, $reason ?? 'Order terminal');
                $revoked++;
            }

            return $revoked;
        });
    }
}
