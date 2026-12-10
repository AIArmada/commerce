<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Queries;

use AIArmada\Docs\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Docs\Features\Lifecycle\Models\DocEInvoiceSubmission;
use AIArmada\Docs\Features\Lifecycle\Models\DocStatusHistory;

final readonly class EloquentLifecycleApi implements LifecycleApi
{
    public function statusHistoryModelClass(): string
    {
        return DocStatusHistory::class;
    }

    public function eInvoiceSubmissionModelClass(): string
    {
        return DocEInvoiceSubmission::class;
    }
}
