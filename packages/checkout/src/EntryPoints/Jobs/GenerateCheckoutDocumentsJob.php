<?php

declare(strict_types=1);

namespace AIArmada\Checkout\EntryPoints\Jobs;

use AIArmada\Checkout\Actions\GenerateCheckoutDocuments;
use AIArmada\CommerceSupport\Contracts\OwnerScopedJob;
use AIArmada\CommerceSupport\Data\OwnerJobContext;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

final class GenerateCheckoutDocumentsJob implements OwnerScopedJob, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use OwnerContextJob;
    use Queueable;

    /**
     * @param  array<string>  $documentTypes
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly string $orderId,
        public readonly array $documentTypes,
        public readonly ?string $ownerType = null,
        public readonly string | int | null $ownerId = null,
        public readonly bool $ownerIsGlobal = false,
    ) {}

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
        app(GenerateCheckoutDocuments::class)->handle($this->sessionId, $this->orderId, $this->documentTypes);
    }
}
