<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\Actions;

use AIArmada\AffiliateNetwork\Data\PostbackDeliveryStatus;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\CreatorPostbackRecord;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksWriteApi;

final readonly class EloquentPostbacksWriteApi implements PostbacksWriteApi
{
    public function __construct(
        private ConfigureCreatorPostback $configureCreatorPostback,
        private DeleteCreatorPostback $deleteCreatorPostback,
        private DeliverCreatorPostback $deliverCreatorPostback,
    ) {}

    public function configure(string $affiliateId, array $data): CreatorPostbackRecord
    {
        return $this->configureCreatorPostback->execute($affiliateId, $data)->toRecord();
    }

    public function update(string $endpointId, string $affiliateId, array $data): CreatorPostbackRecord
    {
        return $this->configureCreatorPostback->execute($affiliateId, $data, $endpointId)->toRecord();
    }

    public function delete(string $endpointId): void
    {
        $this->deleteCreatorPostback->execute($endpointId);
    }

    public function retry(string $deliveryId): PostbackDeliveryStatus
    {
        return $this->deliverCreatorPostback->execute($deliveryId)->status;
    }
}
