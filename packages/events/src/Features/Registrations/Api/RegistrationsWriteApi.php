<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Registrations\Api;

interface RegistrationsWriteApi
{
    public function recordPaymentStatus(string $registrationId, string $paymentStatus): void;

    /**
     * @param  array<int, array<string, mixed>>  $participants
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    public function registerForFree(
        string $scopeType,
        string $scopeId,
        array $participants,
        ?string $registrantType = null,
        ?string $registrantId = null,
        array $options = [],
    ): array;

    /**
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    public function expandComponents(string $parentRegistrationId, array $options = []): array;
}
