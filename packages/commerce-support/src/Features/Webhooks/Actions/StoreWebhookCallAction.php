<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookCallQueries;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final readonly class StoreWebhookCallAction implements StoreWebhookCall
{
    /** @param array<string, mixed> $attributes */
    public function store(string $provider, array $attributes): WebhookCallRecord
    {
        if ($provider === '') {
            throw new InvalidArgumentException('A provider name is required to store a webhook call.');
        }

        $record = new WebhookRecord;
        $columns = Schema::getColumnListing($record->getTable());

        $record->forceFill([
            ...array_intersect_key($attributes, array_flip($columns)),
            'name' => $provider,
        ]);
        $record->save();

        return WebhookCallQueries::recordFrom($record);
    }
}
