<?php

declare(strict_types=1);

namespace AIArmada\Ticketing\Features\Passes\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Seating\Features\Reservations\Api\ReservationsApi;
use AIArmada\Ticketing\Events\PassRevoked;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Queries\MapPassData;
use AIArmada\Ticketing\States\Revoked;
use Carbon\CarbonImmutable;
use RuntimeException;

final readonly class RevokePassAction
{
    public function __construct(
        private ReservationsApi $reservations,
        private MapPassData $mapPassData,
    ) {}

    public function handle(Pass $pass, ?string $reason = null): Pass
    {
        return $pass->getConnection()->transaction(function () use ($pass, $reason): Pass {
            /** @var Pass $locked */
            $locked = OwnerUiScope::apply(Pass::query(), includeGlobal: false)
                ->whereKey($pass->getKey())->lockForUpdate()->firstOrFail();

            return $this->handleLocked($locked, $reason);
        });
    }

    public function handleLocked(Pass $locked, ?string $reason = null): Pass
    {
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
        event(new PassRevoked($payload));

        return $locked;
    }
}
