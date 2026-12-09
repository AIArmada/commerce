<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Communications\Contracts\PayloadRedactor;
use AIArmada\Communications\Enums\RecipientRole;
use AIArmada\Communications\Features\Aggregate\Models\CommunicationRecipient;
use AIArmada\Communications\Models\Communication;

final readonly class AddCommunicationRecipientAction
{
    public function __construct(
        private PayloadRedactor $redactor,
    ) {}

    /** @param array<string, mixed>|null $snapshot */
    public function handle(
        string $communicationId,
        string $recipientType,
        string $recipientId,
        RecipientRole $role,
        ?array $snapshot = null,
    ): CommunicationRecipient {
        $communication = Communication::query()->findOrFail($communicationId);

        if (Communication::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(Communication::class, $communicationId);
        }

        $recipient = new CommunicationRecipient;
        $recipient->communication_id = $communication->id;
        $recipient->recipient_type = $recipientType;
        $recipient->recipient_id = $recipientId;
        $recipient->role = $role;
        $recipient->snapshot = $snapshot !== null ? $this->redactor->redact($snapshot) : null;
        $recipient->save();

        return $recipient;
    }
}
