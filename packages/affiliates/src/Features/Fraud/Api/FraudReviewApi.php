<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Fraud\Api;

interface FraudReviewApi
{
    public function fraudSignalModelClass(): string;

    public function execute(string $signalId, FraudSignalStatus $status, ?string $reviewedBy, ?string $reviewNotes = null, bool $rejectLinkedConversion = false): FraudReviewResult;
}
