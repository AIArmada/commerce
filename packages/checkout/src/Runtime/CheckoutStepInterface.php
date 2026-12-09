<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Runtime;

use AIArmada\Checkout\Data\StepResult;
use AIArmada\Checkout\Models\CheckoutSession;

interface CheckoutStepInterface
{
    public function getIdentifier(): string;

    public function getName(): string;

    /**
     * Validate that the step can be executed.
     *
     * @return array<string, string> Validation errors keyed by field name
     */
    public function validate(CheckoutSession $session): array;

    public function handle(CheckoutSession $session): StepResult;

    public function canSkip(CheckoutSession $session): bool;

    public function compensate(CheckoutSession $session): StepResult;

    /**
     * Get the dependencies (other step identifiers) that must run before this step.
     *
     * @return array<string>
     */
    public function getDependencies(): array;
}
