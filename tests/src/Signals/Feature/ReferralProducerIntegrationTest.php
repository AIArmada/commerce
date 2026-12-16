<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Signals\SignalsDomainProducerTestCase;
use AIArmada\Referrals\Actions\AcceptReferralInvite;
use AIArmada\Referrals\Actions\CreateReferralInvite;
use AIArmada\Referrals\Actions\CreateReferralProgram;
use AIArmada\Referrals\Actions\QualifyReferral;
use AIArmada\Referrals\Contracts\VerifiedReferralContactReader;
use AIArmada\Referrals\Enums\ReferralInviteStatus;
use AIArmada\Referrals\Events\ReferralQualified;
use AIArmada\Referrals\Models\ReferralInvite;
use AIArmada\Signals\Features\Ingestion\Actions\ManageSignalConsent;
use AIArmada\Signals\Features\Ingestion\Actions\ProcessSignalInbox;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

uses(SignalsDomainProducerTestCase::class);

it('observes actual referral qualifications only after commit and with current consent', function (): void {
    Queue::fake();
    $property = TrackedProperty::query()->create(['name' => 'Referral producer', 'slug' => 'referral-producer']);
    $program = CreateReferralProgram::run([
        'name' => 'Signals referral',
        'status' => 'active',
        'qualifier_outcome' => 'first_registration',
        'currency' => 'MYR',
        'referrer_reward' => ['driver' => 'manual'],
        'referee_reward' => ['driver' => 'manual'],
    ]);
    $referrer = User::factory()->create();
    app()->instance(VerifiedReferralContactReader::class, new class implements VerifiedReferralContactReader
    {
        public function contacts(string $actorType, string $actorId): array
        {
            if ($actorType !== (new User)->getMorphClass()) {
                return [];
            }

            return [User::query()->findOrFail($actorId)->email];
        }
    });

    $accepted = static function (string $label) use ($program, $referrer): ReferralInvite {
        $invitee = User::factory()->create(['email' => $label . '@example.com']);
        $created = CreateReferralInvite::run($program, $referrer, $invitee->email);

        return AcceptReferralInvite::run((string) $created->token, $invitee, $invitee->email);
    };
    $denied = $accepted('referral-denied');
    $allowed = $accepted('referral-allowed');
    $withdrawn = $accepted('referral-withdrawn');

    QualifyReferral::run($denied, 'registration-denied');
    expect($denied->fresh()->status)->toBe(ReferralInviteStatus::Qualified)
        ->and($denied->rewards()->count())->toBe(2)
        ->and($property->events()->count())->toBe(0);

    $consent = app(ManageSignalConsent::class);
    request()->attributes->set('signals.consent_token', $consent->grant($property->id, 'referral-subject', ['analytics'], CarbonImmutable::now()->addDay()));

    expect(fn () => DB::transaction(function () use ($allowed, $property): void {
        QualifyReferral::run($allowed, 'registration-allowed');
        expect($allowed->fresh()->status)->toBe(ReferralInviteStatus::Qualified)
            ->and($property->events()->count())->toBe(0);

        throw new RuntimeException('rollback referral qualification');
    }))->toThrow(RuntimeException::class, 'rollback referral qualification');
    expect($allowed->fresh()->status)->toBe(ReferralInviteStatus::Accepted)
        ->and($allowed->rewards()->count())->toBe(0)
        ->and($property->events()->count())->toBe(0);

    $result = QualifyReferral::run($allowed, 'registration-allowed');

    app(ProcessSignalInbox::class)->run();

    expect($property->events()->where('event_name', 'referral.qualified')->count())->toBe(1);
    QualifyReferral::run($allowed, 'registration-allowed');
    event(new ReferralQualified($result->invite, $result->rewards));

    $signal = $property->events()->where('event_name', 'referral.qualified')->sole();
    expect($signal->source_event_id)->toBe(hash('sha256', $allowed->id))
        ->and($signal->owner_id)->toBe($property->owner_id)
        ->and($signal->owner_type)->toBe($property->owner_type)
        ->and($signal->revenue_minor)->toBe(0)
        ->and($signal->refunded_minor)->toBe(0)
        ->and($signal->properties)->toBeNull()
        ->and($allowed->rewards()->count())->toBe(2);

    $consent->withdraw($property->id, 'referral-subject');
    QualifyReferral::run($withdrawn, 'registration-withdrawn');
    expect($withdrawn->fresh()->status)->toBe(ReferralInviteStatus::Qualified)
        ->and($withdrawn->rewards()->count())->toBe(2)
        ->and($property->events()->count())->toBe(1);
});
