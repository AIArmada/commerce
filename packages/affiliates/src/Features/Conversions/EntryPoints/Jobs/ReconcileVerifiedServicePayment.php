<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Conversions\EntryPoints\Jobs;

use AIArmada\Affiliates\Features\Conversions\Api\VerifiedServicePosting;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use InvalidArgumentException;

final class ReconcileVerifiedServicePayment implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    private function __construct(
        public readonly string $scopeReference,
        public readonly string $externalReference,
        public readonly string $eventType,
        public readonly ?string $correctionReference,
        public readonly ?string $ownerType,
        public readonly ?string $ownerId,
    ) {}

    public static function forCurrentOwner(string $scopeReference, string $externalReference, string $eventType, ?string $correctionReference = null): self
    {
        foreach ([$scopeReference, $externalReference, $eventType, $correctionReference] as $reference) {
            if ($reference !== null && ($reference === '' || $reference !== mb_trim($reference) || mb_strlen($reference) > 120
                || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1)) {
                throw new InvalidArgumentException('Verified service reconciliation requires bounded opaque references.');
            }
        }

        $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('affiliates.owner'));
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        return (new self($scopeReference, $externalReference, $eventType, $correctionReference, $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey()))->afterCommit();
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(VerifiedServicePosting $posting): void
    {
        $owner = OwnerContext::fromTypeAndIdOrFail($this->ownerType, $this->ownerId);

        OwnerContext::withOwner($owner, function () use ($posting): void {
            if ($this->correctionReference !== null) {
                $posting->correctVerifiedService($this->scopeReference, $this->externalReference, $this->eventType, $this->correctionReference);

                return;
            }

            $posting->postVerifiedService($this->scopeReference, $this->externalReference, $this->eventType);
        });
    }
}
