<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Tracking\Actions;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Communications\Enums\TrackingInteractionType;
use AIArmada\Communications\Features\Delivery\Api\TrackingDeliveryEvents;
use AIArmada\Communications\Features\Tracking\Models\CommunicationTrackingToken;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

final class RecordTrackingInteractionAction
{
    public function __construct(
        private readonly TrackingDeliveryEvents $deliveries,
    ) {}

    /** @param array<string, mixed>|null $metadata */
    public function handle(
        string $tokenId,
        TrackingInteractionType | string $interactionType,
        ?array $metadata = null,
    ): string {
        $interaction = $interactionType instanceof TrackingInteractionType
            ? $interactionType
            : TrackingInteractionType::tryFrom($interactionType);

        if ($interaction === null) {
            throw new InvalidArgumentException(
                "Unknown tracking interaction type [{$interactionType}].",
            );
        }

        return (new CommunicationTrackingToken)->getConnection()->transaction(function () use ($interaction, $metadata, $tokenId): string {
            $trackingToken = CommunicationTrackingToken::query()
                ->withoutOwnerScope()
                ->lockForUpdate()
                ->findOrFail($tokenId);

            if (! CommunicationTrackingToken::ownerScopeConfig()->enabled) {
                return $this->apply($trackingToken, $interaction, $metadata);
            }

            $owner = OwnerContext::fromTypeAndIdOrFail($trackingToken->owner_type, $trackingToken->owner_id);

            return OwnerContext::withOwner($owner, fn (): string => $this->apply($trackingToken, $interaction, $metadata));
        });
    }

    /** @param array<string, mixed>|null $metadata */
    private function apply(
        CommunicationTrackingToken $trackingToken,
        TrackingInteractionType $interaction,
        ?array $metadata,
    ): string {
        if ($trackingToken->revoked_at !== null) {
            throw new RuntimeException("Tracking token {$trackingToken->id} has been revoked.");
        }

        if ($trackingToken->expires_at !== null && $trackingToken->expires_at->lte(CarbonImmutable::now())) {
            throw new RuntimeException("Tracking token {$trackingToken->id} has expired.");
        }

        $now = CarbonImmutable::now();

        if ($trackingToken->first_used_at === null) {
            $trackingToken->first_used_at = $now;
        }

        $trackingToken->last_used_at = $now;

        if (! $trackingToken->save()) {
            throw new RuntimeException('Tracking token update was cancelled.');
        }

        return $this->deliveries->record($trackingToken->delivery_id, $interaction->value, $metadata);
    }
}
