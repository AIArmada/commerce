<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Delivery\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Contracts\PayloadRedactor;
use AIArmada\Communications\Features\Delivery\Models\CommunicationAttempt;
use Carbon\CarbonImmutable;

final readonly class CompleteDeliveryAttemptAction
{
    public function __construct(
        private PayloadRedactor $redactor,
    ) {}

    /** @param array<array-key, mixed> $responsePayload */
    public function handle(
        string $attemptId,
        ?string $providerMessageId = null,
        ?int $durationMs = null,
        array $responsePayload = [],
    ): CommunicationAttempt {
        $attempt = CommunicationAttempt::query()->findOrFail($attemptId);

        if (CommunicationAttempt::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(CommunicationAttempt::class, $attemptId);
        }

        $attempt->provider_message_id = $providerMessageId ?? $attempt->provider_message_id;
        $attempt->duration_ms = $durationMs;
        $attempt->response_payload = $this->redactor->redactResponse($responsePayload);
        $attempt->responded_at = CarbonImmutable::now();
        $attempt->save();

        return $attempt;
    }
}
