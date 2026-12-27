<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\Ticketing\Features\Passes\Models\Pass;

final readonly class RevokePassesForOrderAction
{
    private const array REVOCABLE_STATUSES = ['issued', 'activated', 'used', 'cancelled'];

    private const int CHUNK_SIZE = 100;

    public function __construct(private RevokePassAction $revokePass) {}

    public function handle(string $orderId, ?string $reason = null): int
    {
        return (new Pass)->getConnection()->transaction(function () use ($orderId, $reason): int {
            $revoked = 0;
            $lastId = null;

            do {
                $query = Pass::query()
                    ->forOwner(includeGlobal: false)
                    ->where('metadata->order_id', $orderId)
                    ->whereIn('status', self::REVOCABLE_STATUSES)
                    ->orderBy('id')
                    ->limit(self::CHUNK_SIZE)
                    ->lockForUpdate();

                if ($lastId !== null) {
                    $query->where('id', '>', $lastId);
                }

                $passes = $query->get();

                foreach ($passes as $pass) {
                    $this->revokePass->handleLocked($pass, $reason ?? 'Order terminal');
                    $revoked++;
                    $lastId = (string) $pass->getKey();
                }
            } while ($passes->count() === self::CHUNK_SIZE);

            return $revoked;
        });
    }
}
