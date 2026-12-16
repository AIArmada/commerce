<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionMaturity;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionQualification;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\QualifiedConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;

function maturityAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Maturity Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function maturityConversion(Affiliate $affiliate, string $reference, ?string $policyVersionId, CarbonImmutable $matureAt): AffiliateConversion
{
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'affiliate_program_id' => $policyVersionId !== null ? '00000000-0000-0000-0000-000000000000' : null,
        'program_policy_version_id' => $policyVersionId,
        'external_reference' => $reference,
        'subtotal_minor' => 10000,
        'value_minor' => 10000,
        'commission_minor' => 1000,
        'commission_currency' => 'USD',
        'status' => QualifiedConversion::class,
        'occurred_at' => CarbonImmutable::now()->subDays(60),
        'mature_at' => $matureAt,
    ]);

    app(ApplyConversionAccounting::class)->handle($conversion);

    return $conversion->fresh();
}

test('persisted mature_at dates drive maturity instead of the global default', function (): void {
    $affiliate = maturityAffiliate('MAT001');
    $conversion = maturityConversion($affiliate, 'MAT-001', null, CarbonImmutable::now()->addDays(5));

    expect(app(ConversionMaturity::class)->mature((string) $conversion->getKey()))->toBeFalse();

    $conversion->forceFill(['mature_at' => CarbonImmutable::now()->subDay()])->save();

    expect(app(ConversionMaturity::class)->mature((string) $conversion->getKey()))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('event-based qualification and holds gate maturity until resolved', function (): void {
    $program = AffiliateProgram::create([
        'name' => 'Maturity Program',
        'slug' => 'maturity-program',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'qualification_event' => 'delivered',
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    $affiliate = maturityAffiliate('MAT002');
    $conversion = maturityConversion($affiliate, 'MAT-002', $versionId, CarbonImmutable::now()->subDay());
    $conversion->forceFill(['affiliate_program_id' => (string) $program->getKey()])->save();

    $maturity = app(ConversionMaturity::class);
    $qualification = app(ConversionQualification::class);

    expect($maturity->mature((string) $conversion->getKey()))->toBeFalse();

    expect(fn () => $qualification->recordQualificationEvent((string) $conversion->getKey(), 'paid'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $qualification->recordQualificationEvent((string) $conversion->getKey(), 'delivered', CarbonImmutable::now()->subDays(61)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $qualification->recordQualificationEvent((string) $conversion->getKey(), 'delivered', CarbonImmutable::now()->addDay()))
        ->toThrow(InvalidArgumentException::class)
        ->and($conversion->fresh()->qualified_at)->toBeNull();

    expect($qualification->recordQualificationEvent((string) $conversion->getKey(), 'delivered'))->toBeTrue()
        ->and($conversion->fresh()->qualified_at)->not->toBeNull();

    $qualification->placeHold((string) $conversion->getKey(), 'chargeback review');

    expect($maturity->mature((string) $conversion->getKey()))->toBeFalse();

    $qualification->releaseHold((string) $conversion->getKey());

    expect($maturity->mature((string) $conversion->getKey()))->toBeTrue();
});
