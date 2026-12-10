<?php

declare(strict_types=1);

namespace AIArmada\Events\Features\Governance\Api;

interface GovernanceApi
{
    public function submissionModelClass(): string;

    public function approvalRequestModelClass(): string;

    public function submissionMorphClass(): string;
}
