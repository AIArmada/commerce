<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimDeadlines;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Http\Controllers\ConversionEvidenceClaimController;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;

it('supports explicitly registered host claim transport with server deadlines and domain authorization', function (): void {
    Route::post('/host/claims/{scope}', [ConversionEvidenceClaimController::class, 'submit']);
    Route::get('/host/claims/{scope}/own', [ConversionEvidenceClaimController::class, 'own']);
    Route::get('/host/claims/{scope}/all', [ConversionEvidenceClaimController::class, 'scope']);
    Route::get('/host/claims/{scope}/{claim}', [ConversionEvidenceClaimController::class, 'show'])->whereUuid('claim');
    Route::get('/host/claims/{scope}/{claim}/history', [ConversionEvidenceClaimController::class, 'history'])->whereUuid('claim');
    Route::post('/host/claims/{scope}/{claim}/transition', [ConversionEvidenceClaimController::class, 'transition'])->whereUuid('claim');

    $actor = 'customer';
    $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
    $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
        if ($scope !== 'merchant-1') {
            return null;
        }

        return match ($operation) {
            'submit', 'list_own' => $actor === 'customer' ? $actor : null,
            'list_scope', 'merchant_confirm' => $actor === 'merchant' ? $actor : null,
            'read' => $actor === $claimant || $actor === 'merchant' ? $actor : null,
            'reject' => $actor === 'reviewer' ? $actor : null,
            default => null,
        };
    });
    app()->instance(ConversionEvidenceClaimAccess::class, $access);

    $deadline = CarbonImmutable::now()->addDay()->startOfSecond();
    $deadlines = Mockery::mock(ConversionEvidenceClaimDeadlines::class);
    $deadlines->shouldReceive('responseDeadline')->with('merchant-1', 'submission-1')->andReturn($deadline);
    $deadlines->shouldReceive('appealDeadline')->andReturn($deadline);
    app()->instance(ConversionEvidenceClaimDeadlines::class, $deadlines);

    OwnerContext::withOwner(null, function () use (&$actor, $deadline): void {
        $url = '/host/claims/merchant-1';
        $payload = [
            'external_reference' => 'invoice-1',
            'event_type' => 'service_paid',
            'reported_minor' => 5000,
            'currency' => 'MYR',
            'evidence_reference' => 'receipt-1',
            'submission_reference' => 'submission-1',
        ];

        $this->postJson($url, [...$payload, 'response_deadline' => $deadline->addYear()->toISOString()])
            ->assertUnprocessable();
        $response = $this->postJson($url, $payload)->assertOk()->assertJsonPath('status', 'pending');
        $id = $response->json('id');
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('id', $id);
        $this->getJson($url . '/own')->assertOk()->assertJsonCount(1);
        $this->getJson($url . '/all')->assertForbidden();
        $this->getJson('/host/claims/merchant-2/' . $id)->assertNotFound();

        $actor = 'merchant';
        $this->getJson($url . '/all')->assertOk()->assertJsonCount(1);
        $this->postJson($url . '/' . $id . '/transition', [
            'action' => 'merchant_confirm',
            'action_reference' => 'confirmation',
            'expected_version' => 1,
            'evidence_reference' => 'merchant-receipt',
        ])->assertOk()->assertJsonPath('status', 'merchant_confirmed');

        $actor = 'reviewer';
        $resolution = [
            'action' => 'reject',
            'action_reference' => 'review',
            'expected_version' => 2,
            'reason_code' => 'invalid_evidence',
        ];
        $this->postJson($url . '/' . $id . '/transition', [...$resolution, 'appeal_deadline' => $deadline->addYear()->toISOString()])
            ->assertUnprocessable();
        $this->postJson($url . '/' . $id . '/transition', $resolution)->assertOk()->assertJsonPath('status', 'rejected');

        $actor = 'customer';
        $this->getJson($url . '/' . $id)->assertOk()->assertJsonPath('version', 3);
        $this->getJson($url . '/' . $id . '/history')->assertOk()->assertJsonCount(3);
    });
});
