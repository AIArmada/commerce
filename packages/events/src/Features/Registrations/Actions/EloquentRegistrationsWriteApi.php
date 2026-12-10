<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Actions;

use AIArmada\Events\Features\Registrations\Api\RegistrationsWriteApi;

final readonly class EloquentRegistrationsWriteApi implements RegistrationsWriteApi
{
    public function __construct(
        private readonly RegisterForFreeAction $registerForFree,
        private readonly CreateEventComponentRegistrationsAction $expandComponents,
        private readonly RecordRegistrationPaymentStatusAction $paymentStatus,
    ) {}

    public function recordPaymentStatus(string $registrationId, string $paymentStatus): void
    {
        $this->paymentStatus->handle($registrationId, $paymentStatus);
    }

    public function registerForFree(
        string $scopeType,
        string $scopeId,
        array $participants,
        ?string $registrantType = null,
        ?string $registrantId = null,
        array $options = [],
    ): array {
        return $this->registerForFree->execute(
            scopeType: $scopeType,
            scopeId: $scopeId,
            participants: $participants,
            registrantType: $registrantType,
            registrantId: $registrantId,
            options: $options,
        );
    }

    public function expandComponents(string $parentRegistrationId, array $options = []): array
    {
        return $this->expandComponents->handle($parentRegistrationId, options: $options);
    }
}
