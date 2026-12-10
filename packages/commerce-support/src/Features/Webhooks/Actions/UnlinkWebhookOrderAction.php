<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\UnlinkWebhookOrder;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookOwnerResolver;
use InvalidArgumentException;

final readonly class UnlinkWebhookOrderAction implements UnlinkWebhookOrder
{
    public function __construct(private WebhookOwnerResolver $owners) {}

    public function handle(string $provider, string $orderId, WebhookOwnerTuple $owner): int
    {
        if ($provider === '' || $orderId === '') {
            throw new InvalidArgumentException('Webhook unlink requires a provider, order and complete owner identity.');
        }

        $record = new WebhookRecord;

        if (! $record->getConnection()->getSchemaBuilder()->hasColumn($record->getTable(), 'order_id')) {
            return 0;
        }

        $query = WebhookRecord::query()
            ->where('name', $provider)
            ->where('order_id', $orderId);

        return $this->owners->resolveExactTuple($provider, $owner)->applyTo($query)
            ->update(['order_id' => null]);
    }
}
