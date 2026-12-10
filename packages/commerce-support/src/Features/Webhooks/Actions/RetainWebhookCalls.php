<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookOwnerResolver;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;

final readonly class RetainWebhookCalls implements WebhookRetention
{
    public function __construct(private WebhookOwnerResolver $owners) {}

    public function count(string $provider, ?WebhookOwnerTuple $owner, DateTimeImmutable $cutoff, string $status): int
    {
        return $this->query($provider, $owner, $cutoff, $status)->count();
    }

    public function delete(string $provider, ?WebhookOwnerTuple $owner, DateTimeImmutable $cutoff, string $status): int
    {
        return $this->query($provider, $owner, $cutoff, $status)->delete();
    }

    /** @return Builder<WebhookRecord> */
    private function query(string $provider, ?WebhookOwnerTuple $owner, DateTimeImmutable $cutoff, string $status): Builder
    {
        if ($provider === '' || ! in_array($status, ['processed', 'failed', 'superseded', 'all'], true) || $cutoff >= CarbonImmutable::now()) {
            throw new InvalidArgumentException('A provider, past cutoff date and valid webhook status are required.');
        }

        $query = WebhookRecord::query()
            ->where('name', $provider)
            ->where('created_at', '<', $cutoff)
            ->where('status', '!=', 'processing');

        $query = $this->owners->resolve($provider, $owner)->applyTo($query);

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        return $query;
    }
}
