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
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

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

            if ($notification->delivery_token !== null && $notification->delivery_available_at?->isFuture()) {
                throw new RuntimeException('Claim notification is leased to a delivery worker.');
            }

            if ($this->authorizedQuery($scopeReference, 'acknowledge_notification')->where('claim_id', $notification->claim_id)
                ->where('version', '<', $notification->version)->whereNull('acknowledged_at')->exists()) {
                throw new RuntimeException('Earlier claim notifications must be acknowledged first.');
            }

            $notification->acknowledged_at = CarbonImmutable::now();
            $notification->delivery_token = null;
            $notification->delivery_available_at = null;

            if (! $notification->save()) {
                throw new RuntimeException('Claim notification acknowledgment was cancelled.');
            }
        }, attempts: 3);
    }

    public function deliverPending(string $scopeReference, int $limit = 50): int
    {
        $this->authorizedQuery($scopeReference, 'acknowledge_notification');
        $this->authorizedQuery($scopeReference, 'list_notifications');

        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Invalid claim notification limit.');
        }

        $connection = (new ConversionEvidenceClaimNotification)->getConnection();
        if ($connection->transactionLevel() !== 0) {
            throw new RuntimeException('Claim notification delivery requires committed records outside an enclosing transaction.');
        }

        if (! app()->bound(ConversionEvidenceClaimNotificationTransport::class)) {
            throw new RuntimeException('Claim notification delivery requires a host transport.');
        }

        $transport = app(ConversionEvidenceClaimNotificationTransport::class);
        $delivered = 0;
        $table = (new ConversionEvidenceClaimNotification)->getTable();

        for ($i = 0; $i < $limit; $i++) {
            $token = (string) Str::uuid();
            $notification = $connection->transaction(function () use ($scopeReference, $table, $token): ?ConversionEvidenceClaimNotification {
                $candidate = $this->authorizedQuery($scopeReference, 'acknowledge_notification')
                    ->whereNull('acknowledged_at')
                    ->where(fn (Builder $query): Builder => $query->whereNull('delivery_available_at')->orWhere('delivery_available_at', '<=', CarbonImmutable::now()))
                    ->whereNotExists(function (QueryBuilder $query) use ($table): void {
                        $query->selectRaw('1')->from($table . ' as earlier')
                            ->whereColumn('earlier.claim_id', $table . '.claim_id')
                            ->whereColumn('earlier.version', '<', $table . '.version')
                            ->whereNull('earlier.acknowledged_at');
                    })
                    ->orderBy('id')->lock('for update skip locked')->first();

                if ($candidate === null) {
                    return null;
                }

                $candidate->delivery_token = $token;
                $candidate->delivery_available_at = CarbonImmutable::now()->addMinutes(5);
                $candidate->delivery_attempts++;
                if (! $candidate->save()) {
                    throw new RuntimeException('Claim notification delivery claim was cancelled.');
                }

                return $candidate;
            }, attempts: 3);

            if ($notification === null) {
                break;
            }

            $record = new ConversionEvidenceClaimNotificationRecord($notification->event_id, $notification->claim_id, $notification->scope_reference, $notification->version, $notification->action, $notification->status);

            try {
                $success = $transport->deliver($record);
            } catch (Throwable $exception) {
                report($exception);
                $success = false;
            }

            $acknowledged = $connection->transaction(function () use ($scopeReference, $notification, $token, $success): bool {
                $current = $this->authorizedQuery($scopeReference, 'acknowledge_notification')
                    ->whereKey($notification->id)->where('delivery_token', $token)->lockForUpdate()->first();

                if ($current === null || $current->acknowledged_at !== null) {
                    return false;
                }

                $current->delivery_token = null;
                $current->delivery_available_at = $success ? null : CarbonImmutable::now()->addSeconds(min(3600, 30 * max(1, $current->delivery_attempts)));
                if ($success) {
                    $current->acknowledged_at = CarbonImmutable::now();
                }
                if (! $current->save()) {
                    throw new RuntimeException('Claim notification delivery result was cancelled.');
                }

                return $success;
            }, attempts: 3);

            if ($acknowledged) {
                $delivered++;
            }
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
