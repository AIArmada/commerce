<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Actions;

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotificationRecord;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotifications;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimNotificationTransport;
use AIArmada\Affiliates\Features\Attribution\Models\ConversionEvidenceClaimNotification;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final class ManageConversionEvidenceClaimNotifications implements ConversionEvidenceClaimNotifications
{
    public function pending(string $scopeReference, int $limit = 50): array
    {
        $query = $this->authorizedQuery($scopeReference, 'list_notifications');

        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Invalid claim notification limit.');
        }

        return array_values($query->whereNull('acknowledged_at')->orderBy('id')->limit($limit)->get()
            ->map(fn (ConversionEvidenceClaimNotification $notification): ConversionEvidenceClaimNotificationRecord => new ConversionEvidenceClaimNotificationRecord(
                $notification->event_id,
                $notification->claim_id,
                $notification->scope_reference,
                $notification->version,
                $notification->action,
                $notification->status,
            ))->all());
    }

    public function acknowledge(string $scopeReference, string $eventId): void
    {
        if (! Str::isUuid($eventId)) {
            throw new InvalidArgumentException('Invalid claim notification event identity.');
        }

        $connection = (new ConversionEvidenceClaimNotification)->getConnection();

        $connection->transaction(function () use ($scopeReference, $eventId): void {
            $notification = $this->authorizedQuery($scopeReference, 'acknowledge_notification')->where('event_id', $eventId)->lockForUpdate()->firstOrFail();

            if ($notification->acknowledged_at !== null) {
                return;
            }

            $notification->acknowledged_at = CarbonImmutable::now();

            if (! $notification->save()) {
                throw new RuntimeException('Claim notification acknowledgment was cancelled.');
            }
        }, attempts: 3);
    }

    public function deliverPending(string $scopeReference, int $limit = 50): int
    {
        $this->authorizedQuery($scopeReference, 'acknowledge_notification');

        if (! app()->bound(ConversionEvidenceClaimNotificationTransport::class)) {
            throw new RuntimeException('Claim notification delivery requires a host transport.');
        }

        $transport = app(ConversionEvidenceClaimNotificationTransport::class);
        $delivered = 0;
        $failedClaims = [];

        foreach ($this->pending($scopeReference, $limit) as $notification) {
            if (isset($failedClaims[$notification->claimId])) {
                continue;
            }

            if (! $transport->deliver($notification)) {
                $failedClaims[$notification->claimId] = true;

                continue;
            }

            $this->acknowledge($scopeReference, $notification->eventId);
            $delivered++;
        }

        return $delivered;
    }

    /** @return Builder<ConversionEvidenceClaimNotification> */
    private function authorizedQuery(string $scope, string $operation): Builder
    {
        $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('affiliates.owner'));
        OwnerContext::assertResolvedOrExplicitGlobal($owner);

        if ($scope === '' || $scope !== mb_trim($scope) || mb_strlen($scope) > 191 || preg_match('/[\x00-\x1F\x7F]/', $scope) === 1) {
            throw new InvalidArgumentException('Invalid claim notification scope.');
        }

        $actor = app()->bound(ConversionEvidenceClaimAccess::class) ? app(ConversionEvidenceClaimAccess::class)->actorReference($scope, $operation, null) : null;

        if ($actor === null || mb_trim($actor) === '') {
            throw new AuthorizationException('Claim notification delivery requires host authorization.');
        }

        return ConversionEvidenceClaimNotification::query()->where('owner_type', $owner?->getMorphClass())->where('owner_id', $owner?->getKey())->where('scope_reference', $scope);
    }
}
