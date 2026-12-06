<?php

declare(strict_types=1);

use AIArmada\Chip\Testing\SimulatesWebhooks;
use AIArmada\Chip\Testing\WebhookSimulator;

/**
 * A test class that uses the SimulatesWebhooks trait.
 */
class TraitTestClass
{
    use SimulatesWebhooks;

    public function testSimulatePaidWebhook(?string $url = null)
    {
        return $this->simulatePaidWebhook($url);
    }

    public function testWithoutWebhookSignatureVerification()
    {
        return $this->withoutWebhookSignatureVerification();
    }
}

describe('SimulatesWebhooks trait', function (): void {
    it('creates paid webhook simulator', function (): void {
        $test = new TraitTestClass;
        $simulator = $test->testSimulatePaidWebhook();

        expect($simulator)->toBeInstanceOf(WebhookSimulator::class);
        expect($simulator->getPayload()['status'])->toBe('paid');
    });

    it('disables signature verification', function (): void {
        config(['chip.webhooks.verify_signature' => true]);

        $test = new TraitTestClass;
        $result = $test->testWithoutWebhookSignatureVerification();

        expect($result)->toBe($test);
        expect(config('chip.webhooks.verify_signature'))->toBeFalse();
    });
});
