<?php

declare(strict_types=1);

namespace AIArmada\CommerceSupport\Features\Webhooks\Actions;

use AIArmada\CommerceSupport\Features\Webhooks\Api\StoreWebhookCall;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookCallRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookOwnerTuple;
use AIArmada\CommerceSupport\Features\Webhooks\Models\WebhookRecord;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookCallQueries;
use AIArmada\CommerceSupport\Features\Webhooks\Queries\WebhookOwnerResolver;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

final readonly class StoreWebhookCallAction implements StoreWebhookCall
{
    public function __construct(private WebhookOwnerResolver $owners) {}

    /** @param array<string, mixed> $attributes */
    public function store(string $provider, array $attributes): WebhookCallRecord
    {
        if ($provider === '') {
            throw new InvalidArgumentException('A provider name is required to store a webhook call.');
        }

        $attributes = $this->applyOwner($provider, $attributes);

        $record = new WebhookRecord;
        $columns = Schema::getColumnListing($record->getTable());

        $record->forceFill([
            ...array_intersect_key($attributes, array_flip($columns)),
            'name' => $provider,
        ]);
        $record->save();

        return WebhookCallQueries::recordFrom($record);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function applyOwner(string $provider, array $attributes): array
    {
        $ownerType = $attributes['owner_type'] ?? null;
        $ownerId = $attributes['owner_id'] ?? null;
        $hasTuple = array_key_exists('owner_type', $attributes) || array_key_exists('owner_id', $attributes);

        if (! $hasTuple) {
            $stamped = $this->owners->resolveForStore($provider, null);

            if ($stamped !== null) {
                $attributes['owner_type'] = $stamped->ownerType;
                $attributes['owner_id'] = $stamped->ownerId;
            }

            return $attributes;
        }

        if (($ownerType === null) !== ($ownerId === null)) {
            throw new InvalidArgumentException('Webhook owner type and owner id must both be present or both be null.');
        }

        $tuple = new WebhookOwnerTuple(
            $ownerType === null ? null : (string) $ownerType,
            $ownerId === null ? null : (string) $ownerId,
        );
        $this->owners->resolveForStore($provider, $tuple);

        return $attributes;
    }
}
