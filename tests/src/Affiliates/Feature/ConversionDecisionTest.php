<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Features\Conversions\Api\CartConversionRecording;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionDecisionReader;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

function decisionAffiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => "Decision Test {$code}",
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

test('decision records capture inputs and replay deterministically', function (): void {
    $program = AffiliateProgram::create([
        'name' => 'Decision Program',
        'slug' => 'decision-program',
        'status' => ProgramStatus::Active,
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1500,
        'currency' => 'USD',
    ]);

    $admin = app(ProgramPolicyAdministration::class);
    $versionId = $admin->createDraft((string) $program->getKey(), [
        'commission_type' => 'percentage',
        'commission_value' => 2500,
        'maturity_days' => 14,
    ]);
    $admin->activate($versionId, CarbonImmutable::now()->subDay());

    $affiliate = decisionAffiliate('DEC001');
    AffiliateProgramMembership::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $program->getKey(),
        'status' => MembershipStatus::Approved,
        'applied_at' => CarbonImmutable::now()->subDays(3),
        'approved_at' => CarbonImmutable::now()->subDays(2),
    ]);
    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_program_id' => (string) $program->getKey(),
        'external_reference' => 'DEC-001',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    $reader = app(ConversionDecisionReader::class);
    $decision = $reader->decisionFor($data->id, (string) $affiliate->getKey());

    expect(AffiliateConversion::query()->findOrFail($data->id)->decision?->getKey())->toBe($decision?->id);

    expect($decision)->not->toBeNull()
        ->and($decision->programPolicyVersionId)->toBe($versionId)
        ->and($decision->attributionReason)->toBe('explicit_affiliate')
        ->and($decision->commissionMinor)->toBe(2500)
        ->and($decision->snapshot['mode'] ?? null)->toBe('schedule')
        ->and($decision->maturityEvidence['maturity_days'] ?? null)->toBe(14);

    $replay = $reader->replay($data->id);

    expect($replay['hash_matches'])->toBeTrue()
        ->and($replay['commission_matches'])->toBeTrue()
        ->and($replay['expected_commission_minor'])->toBe(2500);
});

test('decision disclosure is permission-aware and tampering breaks the replay hash', function (): void {
    $affiliate = decisionAffiliate('DEC002');
    $other = decisionAffiliate('DEC003');

    $cart = app('cart')->getCurrentCart();
    $data = app(CartConversionRecording::class)->record($cart, [
        'affiliate_id' => (string) $affiliate->getKey(),
        'external_reference' => 'DEC-002',
        'conversion_type' => 'purchase',
        'subtotal' => 10000,
        'total' => 10000,
        'commission_currency' => 'USD',
    ]);

    $reader = app(ConversionDecisionReader::class);

    expect($reader->decisionFor($data->id, (string) $other->getKey()))->toBeNull()
        ->and($reader->decisionFor($data->id, (string) $affiliate->getKey()))->not->toBeNull();

    $decision = $reader->decisionFor($data->id);
    $tampered = json_encode(array_merge($decision->snapshot ?? [], ['mode' => 'explicit']));

    DB::table(config('affiliates.database.tables.conversion_decisions', 'affiliate_conversion_decisions'))
        ->where('id', $decision->id)
        ->update(['snapshot' => $tampered]);

    expect($reader->replay($data->id)['hash_matches'])->toBeFalse();
});
