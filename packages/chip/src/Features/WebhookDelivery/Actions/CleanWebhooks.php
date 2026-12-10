<?php

declare(strict_types=1);

namespace AIArmada\Chip\Features\WebhookDelivery\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

final readonly class CleanWebhooks
{
    private const WEBHOOK_NAME = 'chip.webhook';

    public function __construct(private WebhookRetention $retention) {}

    public function count(CarbonImmutable $cutoffDate, string $status, ?Model $owner): int
    {
        return $this->retention->count(self::WEBHOOK_NAME, 'chip.owner', $cutoffDate, $status, $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey());
    }

    public function handle(CarbonImmutable $cutoffDate, string $status, ?Model $owner): int
    {
        return $this->retention->delete(self::WEBHOOK_NAME, 'chip.owner', $cutoffDate, $status, $owner?->getMorphClass(), $owner === null ? null : (string) $owner->getKey());
    }
}
