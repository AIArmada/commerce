<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Jobs;

use AIArmada\Checkout\Actions\RedeemCheckoutVouchers;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class RedeemCheckoutVouchersJob implements OwnerScopedJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public readonly string $sessionId,
        public readonly ?string $ownerType = null,
        public readonly string | int | null $ownerId = null,
        public readonly bool $ownerIsGlobal = false,
    ) {}

    /** @return list<int> */
    public function backoff(): array
    {
        return [5, 30, 120, 300];
    }

    public function ownerContext(): OwnerJobContext
    {
        return new OwnerJobContext(
            ownerType: $this->ownerType,
            ownerId: $this->ownerId,
            ownerIsGlobal: $this->ownerIsGlobal,
        );
    }

    protected function performJob(): void
    {
        $session = CheckoutSession::query()->forOwner(includeGlobal: false)->find($this->sessionId);

        if ($session !== null) {
            app(RedeemCheckoutVouchers::class)->handle($session);
        }
    }
}
