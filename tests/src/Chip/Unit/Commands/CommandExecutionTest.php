<?php

declare(strict_types=1);

use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\CleanWebhooksCommand;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Commands\RetryWebhooksCommand;

it('exposes the cleanup options and their public defaults', function (): void {
    $definition = (new CleanWebhooksCommand)->getDefinition();

    expect($definition->getOption('days')->getDefault())->toBe('30')
        ->and($definition->getOption('status')->getDefault())->toBe('processed')
        ->and($definition->hasOption('dry-run'))->toBeTrue();
});

it('exposes the retry options and their public defaults', function (): void {
    $definition = (new RetryWebhooksCommand)->getDefinition();

    expect($definition->getOption('limit')->getDefault())->toBe('100')
        ->and($definition->hasOption('dry-run'))->toBeTrue();
});
