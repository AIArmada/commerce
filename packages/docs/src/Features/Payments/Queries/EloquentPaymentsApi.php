<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Payments\Queries;

use AIArmada\Docs\Features\Payments\Actions\EditDocPayment;
use AIArmada\Docs\Features\Payments\Actions\RecordDocPayment;
use AIArmada\Docs\Features\Payments\Api\PaymentsApi;
use AIArmada\Docs\Features\Payments\Models\DocPayment;

final readonly class EloquentPaymentsApi implements PaymentsApi
{
    public function __construct(
        private RecordDocPayment $recorder,
        private EditDocPayment $editor,
    ) {}

    public function paymentModelClass(): string
    {
        return DocPayment::class;
    }

    public function recordPayment(string $docId, array $data): string
    {
        return $this->recorder->record($docId, $data);
    }

    public function editPayment(string $docId, string $paymentId, array $data): void
    {
        $this->editor->edit($docId, $paymentId, $data);
    }
}
