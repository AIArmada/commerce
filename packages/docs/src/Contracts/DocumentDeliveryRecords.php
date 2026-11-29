<?php

declare(strict_types=1);

namespace AIArmada\Docs\Contracts;

interface DocumentDeliveryRecords
{
    public function deleteForDocument(string $docId): void;
}
