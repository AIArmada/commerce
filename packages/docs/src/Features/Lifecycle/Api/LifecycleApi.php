<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Lifecycle\Api;

interface LifecycleApi
{
    /** @return class-string */
    public function statusHistoryModelClass(): string;

    /** @return class-string */
    public function eInvoiceSubmissionModelClass(): string;
}
