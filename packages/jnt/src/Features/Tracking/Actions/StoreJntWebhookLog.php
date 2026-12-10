<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\SensitiveAttributes;
use AIArmada\Jnt\Features\Orders\Api\ReadTrackingOrderOwner;
use AIArmada\Jnt\Support\InheritedOwnerGuard;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use Throwable;

final readonly class StoreJntWebhookLog
{
    public const WEBHOOK_NAME = 'jnt.webhooks.status';

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSED = 'processed';

    public const STATUS_FAILED = 'failed';

    private const MODEL_LABEL = 'AIArmada\\Jnt\\Features\\Tracking\\Models\\JntWebhookLog';

    /**
     * @var list<string>
     */
    private const ATTRIBUTES = [
        'name',
        'url',
        'order_id',
        'tracking_number',
        'order_reference',
        'digest',
        'headers',
        'payload',
        'processing_status',
        'processing_error',
        'processed_at',
        'owner_type',
        'owner_id',
    ];

    public function __construct(
        private ReadTrackingOrderOwner $readTrackingOrderOwner,
        private StoreWebhookCall $storeWebhookCall,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function handle(array $attributes): WebhookCallRecord
    {
        $attributes['name'] ??= self::WEBHOOK_NAME;
        $attributes['url'] ??= '';

        $attributes = $this->applyOwnerOnCreate($attributes);

        $orderId = $attributes['order_id'] ?? null;

        if ($orderId !== null) {
            $attributes = $this->resolveOwnerForOrder($attributes, (string) $orderId);
        }

        $record = $this->storeWebhookCall->store(self::WEBHOOK_NAME, $attributes);

        $this->logActivity($attributes);

        return $record;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applyOwnerOnCreate(array $attributes): array
    {
        $config = OwnerScopeConfigFactory::fromConfig('jnt.owner');

        if (! $config->enabled) {
            return $attributes;
        }

        $ownerType = $attributes['owner_type'] ?? null;
        $ownerId = $attributes['owner_id'] ?? null;

        if (($ownerType === null) !== ($ownerId === null)) {
            throw new InvalidArgumentException('Owner type and owner id must both be present or both be null.');
        }

        if ($ownerType !== null) {
            $this->assertOwnerMatchesCurrentContext((string) $ownerType, (string) $ownerId);

            return $attributes;
        }

        $owner = OwnerContext::resolveConfigured($config);

        if ($owner === null) {
            OwnerContext::assertResolvedOrExplicitGlobal(
                $owner,
                sprintf('%s requires an owner context before creating records. Use OwnerContext::withOwner(null, ...) for explicit global records.', self::MODEL_LABEL),
            );

            return $attributes;
        }

        if (! $config->autoAssignOnCreate) {
            return $attributes;
        }

        $attributes['owner_type'] = $owner->getMorphClass();
        $attributes['owner_id'] = (string) $owner->getKey();

        return $attributes;
    }

    private function assertOwnerMatchesCurrentContext(string $ownerType, string $ownerId): void
    {
        $owner = OwnerContext::resolveConfigured(OwnerScopeConfigFactory::fromConfig('jnt.owner'));

        if ($owner === null) {
            throw new AuthorizationException(sprintf('A matching owner context is required to create owned %s records.', self::MODEL_LABEL));
        }

        if ($ownerType === $owner->getMorphClass() && $ownerId === (string) $owner->getKey()) {
            return;
        }

        throw new AuthorizationException(sprintf('Cross-owner create blocked for %s.', self::MODEL_LABEL));
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function resolveOwnerForOrder(array $attributes, string $orderId): array
    {
        try {
            $order = $this->readTrackingOrderOwner->findForLog($orderId);
        } catch (Throwable $exception) {
            throw new InvalidArgumentException('Invalid order_id for JntWebhookLog.', previous: $exception);
        }

        if ($order === null) {
            throw new InvalidArgumentException('Invalid order_id for JntWebhookLog.');
        }

        $ownerType = $attributes['owner_type'] ?? null;
        $ownerId = $attributes['owner_id'] ?? null;

        if ($ownerType !== null || $ownerId !== null) {
            if ($order->ownerType !== $ownerType
                || (string) $order->ownerId !== (string) $ownerId) {
                throw new InvalidArgumentException(
                    'JntWebhookLog order_id belongs to a different owner than the current context.',
                );
            }

            InheritedOwnerGuard::assertMatchesContext($ownerType, $ownerId, self::MODEL_LABEL);

            return $attributes;
        }

        $attributes['owner_type'] = $order->ownerType;
        $attributes['owner_id'] = $order->ownerId;

        InheritedOwnerGuard::assertMatchesContext($attributes['owner_type'], $attributes['owner_id'], self::MODEL_LABEL);

        return $attributes;
    }

    /** @param array<string, mixed> $attributes */
    private function logActivity(array $attributes): void
    {
        $loggable = SensitiveAttributes::exclude(self::ATTRIBUTES);

        activity('commerce')
            ->withProperties(['attributes' => array_intersect_key($attributes, array_flip($loggable))])
            ->log('JntWebhookLog was created');
    }
}
