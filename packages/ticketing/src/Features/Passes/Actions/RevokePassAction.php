<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Reservations\Api\ReservationsWriteApi;
use AIArmada\Ticketing\Events\PassRevoked;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassData;
use AIArmada\Ticketing\States\Revoked;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class RevokePassAction
{
    public function __construct(
        private ReservationsWriteApi $reservations,
        private MapPassData $mapPassData,
    ) {}

    public function handle(Pass $pass, ?string $reason = null): Pass
    {
        return $pass->getConnection()->transaction(function () use ($pass, $reason): Pass {
            /** @var Pass $locked */
            $locked = OwnerUiScope::apply(Pass::query(), includeGlobal: false)
                ->whereKey($pass->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status instanceof Revoked) {
                return $locked;
            }

            $locked->revoked_at ??= CarbonImmutable::now();
            $locked->status_reason = $reason;
            $locked->requireState()->transitionTo(Revoked::class);

            if ($locked->isDirty('status')) {
                throw new RuntimeException('Pass state transition was cancelled.');
            }

            $this->reservations->releaseAllocations(
                allocToType: $locked->getMorphClass(),
                allocToId: (string) $locked->getKey(),
            );

            $payload = $this->mapPassData->handle($locked);
            $locked->getConnection()->afterCommit(fn () => event(new PassRevoked($payload)));

            return $locked;
        });
    }
}
