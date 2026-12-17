<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EngineRace;

test('outcome recording fails closed when the attribution is rebound under lock', function (): void {
    $this->useEngine();

    $affiliate = Affiliate::create([
        'code' => 'RACE-REBIND-' . Str::upper(Str::random(8)),
        'name' => 'Race Rebind Affiliate',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);

    $makeProgram = static function (string $name): AffiliateProgram {
        return AffiliateProgram::create([
            'name' => $name,
            'slug' => 'race-rebind-' . Str::uuid(),
            'status' => ProgramStatus::Active,
            'visibility' => ProgramVisibility::Public,
            'requires_approval' => false,
            'commission_type' => CommissionType::Percentage,
            'default_commission_rate_basis_points' => 1000,
            'currency' => 'USD',
            'cookie_lifetime_days' => 30,
        ]);
    };

    $programA = $makeProgram('Race Rebind Program A');
    $programB = $makeProgram('Race Rebind Program B');

    $link = AffiliateLink::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => (string) $programA->getKey(),
        'destination_url' => 'https://example.com/event',
        'tracking_url' => 'https://example.com/go/race-rebind',
    ]);

    $now = CarbonImmutable::now();
    $attribution = AffiliateAttribution::create([
        'affiliate_id' => (string) $affiliate->getKey(),
        'affiliate_code' => $affiliate->code,
        'affiliate_link_id' => (string) $link->getKey(),
        'affiliate_program_id' => (string) $programA->getKey(),
        'subject_key' => 'event:race-rebind',
        'cookie_value' => 'race-rebind-cookie',
        'cart_instance' => 'default',
        'first_seen_at' => $now,
        'last_referred_at' => $now,
        'last_seen_at' => $now,
        'last_cookie_seen_at' => $now,
        'expires_at' => $now->addDays(30),
    ]);

    $attributionId = (string) $attribution->getKey();
    $programBId = (string) $programB->getKey();

    $results = EngineRace::run([
        'rebinder' => static function (string $workdir) use ($attributionId, $programBId): array {
            DB::beginTransaction();

            try {
                $row = AffiliateAttribution::query()->lockForUpdate()->findOrFail($attributionId);
                $row->forceFill(['affiliate_program_id' => $programBId])->save();
                EngineRace::publishDatabasePid($workdir . '/rebinder.pid');
                EngineRace::awaitBlockedPeer($workdir . '/poster.pid');
                DB::commit();

                return ['rebound' => true];
            } catch (Throwable $exception) {
                DB::rollBack();

                throw $exception;
            }
        },
        'poster' => static function (string $workdir) use ($attributionId): array {
            EngineRace::publishDatabasePid($workdir . '/poster.pid');
            EngineRace::awaitMarker($workdir . '/rebinder.pid');

            try {
                app(OutcomePosting::class)->post(
                    attributionId: $attributionId,
                    conversionType: 'event_checkin',
                    businessKey: 'race-rebind:1',
                    payload: ['dispatch_event' => false],
                );

                return ['result' => 'created'];
            } catch (InvalidArgumentException) {
                return ['result' => 'invalid_argument'];
            }
        },
    ]);

    expect($results['poster']['result'] ?? null)->toBe('invalid_argument')
        ->and($results['rebinder']['rebound'] ?? null)->toBeTrue()
        ->and(AffiliateConversion::query()->count())->toBe(0)
        ->and(AffiliateAttribution::query()->findOrFail($attributionId)->affiliate_program_id)->toBe($programBId);
});
