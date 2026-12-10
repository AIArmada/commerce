<?php

declare(strict_types=1);

namespace AIArmada\AffiliateNetwork\Features\Postbacks\Api;

use AIArmada\AffiliateNetwork\Data\PostbackDeliveryStatus;

interface PostbacksWriteApi
{
    /** @param array<string, mixed> $data */
    public function configure(string $affiliateId, array $data): CreatorPostbackRecord;

    /** @param array<string, mixed> $data */
    public function update(string $endpointId, string $affiliateId, array $data): CreatorPostbackRecord;

    public function delete(string $endpointId): void;

    public function retry(string $deliveryId): PostbackDeliveryStatus;
}
