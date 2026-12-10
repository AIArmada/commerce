<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\Actions;

use AIArmada\AffiliateNetwork\Data\PostbackDeliveryStatus;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\CreatorPostbackRecord;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksWriteApi;

final class EloquentPostbacksWriteApi implements PostbacksWriteApi
{
    public function configure(string $affiliateId, array $data): CreatorPostbackRecord
    {
        return app(ConfigureCreatorPostback::class)->execute($affiliateId, $data)->toRecord();
    }

    public function update(string $endpointId, string $affiliateId, array $data): CreatorPostbackRecord
    {
        return app(ConfigureCreatorPostback::class)->execute($affiliateId, $data, $endpointId)->toRecord();
    }

    public function delete(string $endpointId): void
    {
        app(DeleteCreatorPostback::class)->execute($endpointId);
    }

    public function retry(string $deliveryId): PostbackDeliveryStatus
    {
        return app(DeliverCreatorPostback::class)->execute($deliveryId)->status;
    }
}
