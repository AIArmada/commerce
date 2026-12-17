<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Signals\SignalsTestCase;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Api\ConsentRead;
use AIArmada\Signals\Features\Ingestion\Api\ConsentTokenResolver;
use AIArmada\Signals\Features\Ingestion\Api\IdentityLinkAdministration;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Signals\Features\Ingestion\Support\RequestConsentTokenResolver;
use Carbon\CarbonImmutable;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

uses(SignalsTestCase::class);

it('round trips mobile SDK batches through withdrawal, renewal and account switching', function (): void {
    app()->bind(ConsentTokenResolver::class, RequestConsentTokenResolver::class);
    $property = TrackedProperty::query()->create(['name' => 'SDK', 'slug' => 'mobile-sdk']);
    $consents = app(ManageSignalConsent::class);
    $grants = [];
    $identities = [];

    foreach (['a', 'a', 'b'] as $index => $account) {
        $subject = 'subject-' . $account;
        $installation = 'installation-' . $account;
        $token = $consents->grant($property->id, $subject, ['analytics', 'identity_linkage'], CarbonImmutable::now()->addDay());
        $grants[] = [
            'writeKey' => $property->write_key,
            'consentToken' => $token,
            'consentRevision' => app(ConsentRead::class)->revision($property->id, $token),
            'anonymousId' => $installation,
        ];
        $identities[] = app(IdentityLinkAdministration::class)->link($property->id, $subject, $token, 'account-' . $account, $installation);
        if ($index === 0) {
            $consents->withdraw($property->id, $subject);
        }
    }

    $input = new InputStream;
    $input->write(json_encode($grants, JSON_THROW_ON_ERROR) . "\n");
    $process = new Process(['node', __DIR__ . '/../../../js/signals-mobile-inbox.mjs']);
    $process->setInput($input)->setTimeout(20);
    $buffer = '';
    $count = 0;
    $process->mustRun(function (string $type, string $chunk) use ($input, &$buffer, &$count): void {
        if ($type !== Process::OUT) {
            return;
        }

        $buffer .= $chunk;
        while (($end = mb_strpos($buffer, "\n")) !== false) {
            $request = json_decode(mb_substr($buffer, 0, $end), true, 512, JSON_THROW_ON_ERROR);
            $buffer = mb_substr($buffer, $end + 1);
            $response = $this->postJson($request['url'], $request['body'], $request['headers'])->assertAccepted();
            $response->assertJsonCount(1, 'receipts');
            if ($count === 0) {
                $response->assertJsonPath('receipts.0.code', 'consent_denied');
            } else {
                $response->assertJsonPath('receipts.0.status', 'pending');
            }
            $input->write(json_encode(['status' => $response->status(), 'body' => $response->json()], JSON_THROW_ON_ERROR) . "\n");
            if (++$count === 3) {
                $input->close();
            }
        }
    });

    expect($count)->toBe(3)
        ->and(array_unique($identities))->toHaveCount(3)
        ->and(app(ProcessSignalInbox::class)->run()['processed'])->toBe(2);

    foreach ($identities as $index => $identity) {
        expect(SignalEvent::query()->where('signal_identity_id', $identity)->count())->toBe($index === 0 ? 0 : 1);
    }
});
