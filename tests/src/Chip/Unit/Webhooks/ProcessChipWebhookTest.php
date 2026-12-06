<?php

declare(strict_types=1);

use AIArmada\Chip\Enums\WebhookEventType;
use AIArmada\Chip\Features\WebhookDelivery\EntryPoints\Jobs\ProcessChipWebhook;
use Spatie\WebhookClient\Models\WebhookCall;

describe('WebhookEventType enum for ProcessChipWebhook', function (): void {
    it('returns null for unknown event', function (): void {
        $type = WebhookEventType::fromString('unknown.event');
        expect($type)->toBeNull();
    });
});

it('derives an event identity safely when provider status and timestamps are nonscalar', function (): void {
    $processor = new ProcessChipWebhook(new WebhookCall);
    $extract = new ReflectionMethod($processor, 'extractEventId');
    $identity = $extract->invoke($processor, ['id' => 'purchase-malformed', 'status' => ['paid'], 'updated_on' => ['invalid']]);

    expect($identity)->toBeString()
        ->and($identity)->toBe($extract->invoke($processor, ['id' => 'purchase-malformed']));
});
