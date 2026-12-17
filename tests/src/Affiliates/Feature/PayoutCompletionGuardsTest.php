<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\PayoutSettlementVerifier;
use AIArmada\Affiliates\Data\PayoutSettlementSubject;
use AIArmada\Affiliates\Data\VerifiedPayoutSettlement;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Exceptions\PayoutCompletionBlockedException;
use AIArmada\Affiliates\Features\Conversions\Actions\ApplyConversionAccounting;
use AIArmada\Affiliates\Features\Conversions\Actions\ReverseAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Actions\VoidAffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionAdministration;
use AIArmada\Affiliates\Features\Conversions\Api\ConversionQualification;
use AIArmada\Affiliates\Features\Conversions\Api\PayoutConversionIntegrity;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PaidConversion;
use AIArmada\Affiliates\Features\Conversions\States\RejectedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ReversedConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycle;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Payouts\Actions\AssertPayoutCompletable;
use AIArmada\Affiliates\Features\Payouts\Actions\CreatePayout;
use AIArmada\Affiliates\Features\Payouts\Actions\UpdatePayoutStatus;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldAdministration;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutReconciliation;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayout;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutEvent;
use AIArmada\Affiliates\Features\Payouts\Models\AffiliatePayoutOperation;
use AIArmada\Affiliates\Features\Payouts\States\CompletedPayout;
use AIArmada\Affiliates\Features\Payouts\States\PendingPayout;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\States\Active;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource\Tables\AffiliateConversionsTable;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

function createCompletionGuardAffiliate(string $status = Active::class): Affiliate
{
    return Affiliate::create([
        'code' => 'CGUARD-' . uniqid(),
        'name' => 'Completion Guard Affiliate',
        'status' => $status,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

function recordCompletionGuardConversion(Affiliate $affiliate, int $commissionMinor = 5000): AffiliateConversion
{
    $conversion = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'CGUARD-' . uniqid(),
        'value_minor' => $commissionMinor * 10,
        'commission_minor' => $commissionMinor,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);

    app(ApplyConversionAccounting::class)->handle($conversion);

    return $conversion;
}

test('reversing a conversion reserved by an open payout throws and moves no money', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    expect(fn (): object => app(ReverseAffiliateConversion::class)->handle($conversion, 'duplicate'))
        ->toThrow(InvalidArgumentException::class, 'reserved by open payout');

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(5000)
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->fresh()->affiliate_payout_id)->toBe((string) $payout->getKey());
});

test('voiding a conversion reserved by an open payout throws', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    app(CreatePayout::class)->handle([$conversion->id]);

    expect(fn (): object => app(VoidAffiliateConversion::class)->handle($conversion, 'fraud'))
        ->toThrow(InvalidArgumentException::class, 'reserved by open payout');

    expect($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('rejects disallowed table status transitions for a reserved conversion', function (string $status): void {
    Gate::before(fn (?object $user): bool => true);

    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    expect(fn (): bool => AffiliateConversionsTable::updateStatus($conversion, $status))
        ->toThrow(InvalidArgumentException::class, 'reserved by open payout');

    expect($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id);
})->with([RejectedConversion::class, PaidConversion::class]);

test('caller-supplied override metadata is stripped when no override is needed', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);

    $payout = app(CreatePayout::class)->handle([$conversion->id], [
        'metadata' => ['payout_override' => ['reason' => 'forged'], 'note' => 'kept'],
    ]);

    expect($payout->metadata['payout_override'] ?? null)->toBeNull()
        ->and($payout->metadata['note'] ?? null)->toBe('kept');

    app(AffiliateLifecycle::class)->disable($affiliate->id);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(InvalidArgumentException::class, 'can no longer receive payouts');
});

test('a reserved conversion becomes reversible after the payout is cancelled', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    app(UpdatePayoutStatus::class)->handle($payout, 'cancelled');

    app(ReverseAffiliateConversion::class)->handle($conversion->fresh(), 'duplicate');

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->available_minor)->toBe(0)
        ->and($balance->lifetime_earnings_minor)->toBe(0)
        ->and($conversion->fresh()->status->equals(ReversedConversion::class))->toBeTrue();
});

test('reversing a paid conversion linked to a completed payout still claws back', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    app(UpdatePayoutStatus::class)->handle($payout, 'completed');

    app(ReverseAffiliateConversion::class)->handle($conversion->fresh(), 'chargeback');

    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh();

    expect($balance->available_minor)->toBe(-5000)
        ->and($conversion->fresh()->status->equals(ReversedConversion::class))->toBeTrue();
});

test('completion refuses when a linked conversion left Approved out of band', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    DB::table((new AffiliateConversion)->getTable())
        ->where('id', $conversion->getKey())
        ->update(['status' => ReversedConversion::value()]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(InvalidArgumentException::class, 'left Approved');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeFalse();
});

test('reconcilePayout refuses completion for a disabled affiliate', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    app(AffiliateLifecycle::class)->disable($affiliate->id);

    expect(fn (): bool => app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), 'completed', ['reference' => 'ext-1']))
        ->toThrow(InvalidArgumentException::class, 'can no longer receive payouts');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeFalse();
});

test('reconcilePayout refuses completion for a paused affiliate', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    app(AffiliateLifecycle::class)->pause($affiliate->id);

    expect(fn (): bool => app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), 'completed', ['reference' => 'ext-1']))
        ->toThrow(InvalidArgumentException::class, 'can no longer receive payouts');
});

test('an override payout completes through the manual path and stamps the override', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);

    app(AffiliateLifecycle::class)->disable($affiliate->id);

    $payout = app(CreatePayout::class)->handle([$conversion->id], [
        'payout_override_reason' => 'Account closed in good standing.',
    ]);

    $completed = app(UpdatePayoutStatus::class)->handle($payout, 'completed');

    expect($completed->status->equals(CompletedPayout::class))->toBeTrue()
        ->and($completed->metadata['payout_override']['override_completed_at'])->not->toBeNull()
        ->and(AffiliatePayoutEvent::query()->where('affiliate_payout_id', $completed->getKey())->where('notes', 'like', '%payout override%')->count())->toBe(1)
        ->and($conversion->fresh()->status->equals(PaidConversion::class))->toBeTrue();
});

test('an override payout completes through the reconciliation path', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);

    app(AffiliateLifecycle::class)->disable($affiliate->id);

    $payout = app(CreatePayout::class)->handle([$conversion->id], [
        'payout_override_reason' => 'Account closed in good standing.',
    ]);

    $changed = app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), 'completed', ['reference' => 'ext-2']);

    expect($changed)->toBeTrue()
        ->and($payout->fresh()->status->equals(CompletedPayout::class))->toBeTrue()
        ->and($payout->fresh()->metadata['payout_override']['override_completed_at'])->not->toBeNull();
});

test('a forged override on a paused affiliate does not unblock completion', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    app(AffiliateLifecycle::class)->pause($affiliate->id);

    DB::table((new AffiliatePayout)->getTable())
        ->where('id', $payout->getKey())
        ->update(['metadata' => json_encode(['payout_override' => ['reason' => 'forged']])]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout->fresh(), 'completed'))
        ->toThrow(InvalidArgumentException::class, 'can no longer receive payouts');
});

function createBareManualPayout(Affiliate $affiliate, ?array $metadata = null): AffiliatePayout
{
    return AffiliatePayout::create([
        'reference' => 'MANUAL-' . uniqid(),
        'status' => PendingPayout::class,
        'total_minor' => 5000,
        'conversion_count' => 0,
        'currency' => 'USD',
        'payee_type' => $affiliate->getMorphClass(),
        'payee_id' => $affiliate->getKey(),
        'metadata' => $metadata,
    ]);
}

test('completing a bare manual payout checks payee eligibility', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $payout = createBareManualPayout($affiliate);

    app(UpdatePayoutStatus::class)->handle($payout, 'completed');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeTrue();
});

test('manual completion cannot pay a Dawah-purpose affiliate', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $affiliate->forceFill(['purpose' => 'share_member'])->save();
    $payout = createBareManualPayout($affiliate);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(InvalidArgumentException::class, 'A non-commercial affiliate payout cannot be completed.');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeFalse();
});

test('completing a bare manual payout refuses a disabled payee without an override', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $payout = createBareManualPayout($affiliate);

    app(AffiliateLifecycle::class)->disable($affiliate->id);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(InvalidArgumentException::class, 'can no longer receive payouts');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeFalse();
});

test('a stamped override unblocks a bare manual payout for a disabled payee', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $payout = createBareManualPayout($affiliate, ['payout_override' => ['reason' => 'Earned before closure']]);

    app(AffiliateLifecycle::class)->disable($affiliate->id);

    app(UpdatePayoutStatus::class)->handle($payout, 'completed');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeTrue()
        ->and($payout->fresh()->metadata['payout_override']['override_completed_at'])->not->toBeNull();
});

test('completing a payout that names no affiliate throws', function (): void {
    $payout = AffiliatePayout::create([
        'reference' => 'MANUAL-' . uniqid(),
        'status' => PendingPayout::class,
        'total_minor' => 5000,
        'conversion_count' => 0,
        'currency' => 'USD',
    ]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(InvalidArgumentException::class, 'names no affiliate');
});

test('linking a foreign affiliate conversion is rejected before it is persisted', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $other = createCompletionGuardAffiliate();
    $foreign = recordCompletionGuardConversion($other);

    expect(fn (): bool => $foreign->update(['affiliate_payout_id' => $payout->getKey()]))
        ->toThrow(InvalidArgumentException::class, 'across 2 affiliates');

    expect($foreign->fresh()->affiliate_payout_id)->toBeNull()
        ->and(AffiliateBalance::query()->where('affiliate_id', $other->getKey())->where('currency', 'USD')->first()->available_minor)->toBe(5000)
        ->and($payout->fresh()->total_minor)->toBe(5000)
        ->and(app(PayoutConversionIntegrity::class)->summary($payout->id, $payout->owner_type, $payout->owner_id, spl_object_id($payout->getConnection()))->count)->toBe(1);
});

test('changing the affiliate of a payout-linked conversion is rejected', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    app(CreatePayout::class)->handle([$conversion->id]);
    $other = createCompletionGuardAffiliate();

    expect(fn (): bool => $conversion->fresh()->update(['affiliate_id' => $other->id]))
        ->toThrow(InvalidArgumentException::class, 'across 2 affiliates');

    expect($conversion->fresh()->affiliate_id)->toBe($affiliate->id);
});

test('changing the currency of a payout-linked conversion is rejected', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    app(CreatePayout::class)->handle([$conversion->id]);

    expect(fn (): bool => $conversion->fresh()->update(['commission_currency' => 'EUR']))
        ->toThrow(InvalidArgumentException::class, 'same currency');

    expect($conversion->fresh()->commission_currency)->toBe('USD');
});

test('a record-only payout accepts conversions for its own affiliate', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = createBareManualPayout($affiliate);

    $conversion->update(['affiliate_payout_id' => $payout->getKey()]);

    expect($conversion->fresh()->affiliate_payout_id)->toBe($payout->getKey())
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->available_minor)->toBe(5000);
});

test('a conversion cannot be linked to another owners payout', function (): void {
    config()->set('affiliates.owner.enabled', true);
    $ownerA = User::query()->create(['name' => 'A', 'email' => uniqid() . '@example.com', 'password' => 'secret']);
    $ownerB = User::query()->create(['name' => 'B', 'email' => uniqid() . '@example.com', 'password' => 'secret']);

    $payout = OwnerContext::withOwner($ownerA, function (): AffiliatePayout {
        $affiliate = createCompletionGuardAffiliate();

        return app(CreatePayout::class)->handle([recordCompletionGuardConversion($affiliate)->id]);
    });

    OwnerContext::withOwner($ownerB, function () use ($payout): void {
        $conversion = recordCompletionGuardConversion(createCompletionGuardAffiliate());

        expect(fn (): bool => $conversion->update(['affiliate_payout_id' => $payout->getKey()]))
            ->toThrow(InvalidArgumentException::class, 'missing or outside the owner scope');

        expect($conversion->fresh()->affiliate_payout_id)->toBeNull();
    });
});

test('completing a payout linked across affiliates throws', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    $other = createCompletionGuardAffiliate();
    $foreign = recordCompletionGuardConversion($other);

    DB::table((new AffiliateConversion)->getTable())
        ->where('id', $foreign->getKey())
        ->update(['affiliate_payout_id' => $payout->getKey()]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'across 2 affiliates');

    expect($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($foreign->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('completion refuses extra same-affiliate conversions that were never reserved', function (bool $reconcile): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $extra = recordCompletionGuardConversion($affiliate);
    $extra->update(['affiliate_payout_id' => $payout->id]);

    expect(fn (): mixed => $reconcile
        ? app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), 'completed', ['reference' => 'provider-reconciliation'])
        : app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'reservation');

    expect($extra->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->available_minor)->toBe(5000);
})->with([false, true]);

test('the gate resolves eligibility in the payout owner scope', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);

    $ownerA = User::query()->create([
        'name' => 'Gate Owner A',
        'email' => 'gate-owner-a-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Gate Owner B',
        'email' => 'gate-owner-b-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $payout = OwnerContext::withOwner($ownerB, function (): AffiliatePayout {
        $affiliate = createCompletionGuardAffiliate();
        $conversion = recordCompletionGuardConversion($affiliate);

        return app(CreatePayout::class)->handle([$conversion->id]);
    });

    $reason = OwnerContext::withOwner($ownerA, fn (): ?string => app(AssertPayoutCompletable::class)->handle($payout));

    expect($reason)->toBeNull();
});

test('completion sync reads conversions in the payout owner scope', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);

    $ownerA = User::query()->create([
        'name' => 'Sync Owner A',
        'email' => 'sync-owner-a-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Sync Owner B',
        'email' => 'sync-owner-b-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);

    [$payout, $conversion] = OwnerContext::withOwner($ownerB, function (): array {
        $affiliate = createCompletionGuardAffiliate();
        $conversion = recordCompletionGuardConversion($affiliate);

        return [app(CreatePayout::class)->handle([$conversion->id]), $conversion];
    });

    $action = app(UpdatePayoutStatus::class);
    $sync = new ReflectionMethod(UpdatePayoutStatus::class, 'syncConversions');
    $sync->setAccessible(true);

    $payout->getConnection()->transaction(function () use ($ownerA, $ownerB, $payout, $sync, $action): void {
        OwnerContext::withOwner($ownerB, fn () => $payout->status->transitionTo(CompletedPayout::class));
        OwnerContext::withOwner($ownerA, fn (): mixed => $sync->invoke($action, $payout, new CompletedPayout($payout)));
    });

    expect($conversion->fresh()->status->equals(PaidConversion::class))->toBeTrue()
        ->and(AffiliatePayoutOperation::query()->withoutGlobalScopes()->findOrFail($payout->affiliate_payout_operation_id)->status)->toBe('completed');
});

test('manual completion refuses mixed-currency linked conversions', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    $eur = AffiliateConversion::create([
        'affiliate_id' => $affiliate->id,
        'affiliate_code' => $affiliate->code,
        'external_reference' => 'CGUARD-EUR-' . uniqid(),
        'value_minor' => 50000,
        'commission_minor' => 5000,
        'commission_currency' => 'EUR',
        'status' => ApprovedConversion::class,
        'occurred_at' => now(),
    ]);

    app(ApplyConversionAccounting::class)->handle($eur);

    DB::table((new AffiliateConversion)->getTable())
        ->where('id', $eur->getKey())
        ->update(['affiliate_payout_id' => $payout->getKey()]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(InvalidArgumentException::class, 'same currency');

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeFalse();
});

test('the gate fails legibly when the affiliate is missing', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    DB::table($affiliate->getTable())->where('id', $affiliate->getKey())->delete();

    expect(fn (): ?string => app(AssertPayoutCompletable::class)->handle($payout->fresh()))
        ->toThrow(PayoutCompletionBlockedException::class, 'missing or outside the payout owner scope');
});

test('bound payout and reservation identities cannot be reassigned', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);

    expect(fn (): bool => $payout->update(['affiliate_payout_operation_id' => null]))
        ->toThrow(LogicException::class, 'reservation identity is immutable')
        ->and(fn (): bool => $payout->fresh()->update(['total_minor' => 1]))
        ->toThrow(LogicException::class, 'reservation identity is immutable')
        ->and(fn (): bool => $operation->update(['affiliate_payout_id' => null]))
        ->toThrow(LogicException::class, 'operation identity is immutable')
        ->and(fn (): bool => $operation->fresh()->update(['amount_minor' => 1]))
        ->toThrow(LogicException::class, 'reservation terms are immutable');

    expect($payout->fresh()->affiliate_payout_operation_id)->toBe($operation->id)
        ->and($operation->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and($operation->fresh()->amount_minor)->toBe(5000);
});

test('terminal payout transitions refuse a broken reservation binding', function (string $status, bool $detachPayout): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);

    if ($detachPayout) {
        DB::table($payout->getTable())->where('id', $payout->id)->update(['affiliate_payout_operation_id' => null]);
    } else {
        DB::table($operation->getTable())->where('id', $operation->id)->update(['affiliate_payout_id' => null]);
    }

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, $status))
        ->toThrow(PayoutCompletionBlockedException::class, 'reservation binding')
        ->and(app(PayoutReconciliation::class)->reconcile($payout->id, $status, ['reference' => 'verified-reference']))->toBeFalse()
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->where('currency', 'USD')->firstOrFail()->available_minor)->toBe(0);
})->with(['completed', 'failed', 'cancelled'])->with([true, false]);

test('a missing reserved balance rolls back payout failure without unlinking conversions', function (bool $reconcile): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->delete();

    expect(fn (): mixed => $reconcile
        ? app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), 'failed', ['reference' => 'provider-reconciliation'])
        : app(UpdatePayoutStatus::class)->handle($payout, 'failed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'reserved balance is missing');

    expect($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and($payout->fresh()->status->getValue())->toBe('pending')
        ->and(AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id)->funds_released_at)->toBeNull();
})->with([false, true]);

test('payout failure refuses to resurrect a conversion changed outside settlement', function (bool $reconcile): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    $conversion->newQuery()->whereKey($conversion->id)->update(['status' => 'rejected']);

    expect(fn (): mixed => $reconcile
        ? app(PayoutReconciliation::class)->reconcile((string) $payout->getKey(), 'failed', ['reference' => 'provider-reconciliation'])
        : app(UpdatePayoutStatus::class)->handle($payout, 'failed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'no longer approved');

    expect($conversion->fresh()->status->getValue())->toBe('rejected')
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->available_minor)->toBe(0);
})->with([false, true]);

test('manual payout reservation refuses duplicate conversion identifiers', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);

    expect(fn (): object => app(CreatePayout::class)->handle([$conversion->id, $conversion->id]))
        ->toThrow(InvalidArgumentException::class, 'unique conversion IDs');

    expect($conversion->fresh()->affiliate_payout_id)->toBeNull()
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->available_minor)->toBe(5000);
});

test('manual payout reservation accepts a normalized conversion currency', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $conversion->newQuery()->whereKey($conversion->id)->update(['commission_currency' => 'usd']);

    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    expect($payout->currency)->toBe('USD')
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->available_minor)->toBe(0);
});

test('manual payout creation cannot reserve funds while an active hold exists', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $holds = app(PayoutHoldAdministration::class);
    $holdId = $holds->place($affiliate->id, 'Manual review');

    expect(fn (): object => app(CreatePayout::class)->handle([$conversion->id]))
        ->toThrow(InvalidArgumentException::class, 'active payout hold')
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->where('currency', 'USD')->first()->fresh()->available_minor)->toBe(5000)
        ->and($conversion->fresh()->affiliate_payout_id)->toBeNull();

    $holds->release($affiliate->id, $holdId);

    expect(app(CreatePayout::class)->handle([$conversion->id])->total_minor)->toBe(5000);
});

test('a hold placed after reservation blocks submission and completion until released', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $holds = app(PayoutHoldAdministration::class);
    $holdId = $holds->place($affiliate->id, 'Review after reservation');

    expect(fn (): ?string => app(AssertPayoutCompletable::class)->handle($payout, false))
        ->toThrow(PayoutCompletionBlockedException::class, 'active payout hold')
        ->and(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'active payout hold')
        ->and(fn (): bool => app(PayoutReconciliation::class)->reconcile($payout->id, 'completed', ['reference' => 'provider-reconciliation']))
        ->toThrow(PayoutCompletionBlockedException::class, 'active payout hold')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();

    $holds->release($affiliate->id, $holdId);

    expect(app(UpdatePayoutStatus::class)->handle($payout, 'completed')->status->equals(CompletedPayout::class))->toBeTrue();
});

test('payout settlement rejects hidden conversions with a forged matching affiliate', function (string $status): void {
    config(['affiliates.owner.enabled' => true, 'affiliates.owner.include_global' => false]);
    $ownerA = User::query()->create(['name' => 'Owner A', 'email' => uniqid() . '@example.com', 'password' => 'secret']);
    $ownerB = User::query()->create(['name' => 'Owner B', 'email' => uniqid() . '@example.com', 'password' => 'secret']);

    [$affiliate, $conversion, $payout] = OwnerContext::withOwner($ownerA, function (): array {
        $affiliate = createCompletionGuardAffiliate();
        $conversion = recordCompletionGuardConversion($affiliate);

        return [$affiliate, $conversion, app(CreatePayout::class)->handle([$conversion->id])];
    });

    $foreign = OwnerContext::withOwner($ownerB, fn (): AffiliateConversion => recordCompletionGuardConversion(createCompletionGuardAffiliate()));

    AffiliateConversion::query()->withoutOwnerScope()->whereKey($foreign->id)->update([
        'affiliate_id' => $affiliate->id,
        'affiliate_payout_id' => $payout->id,
    ]);

    OwnerContext::withOwner($ownerA, function () use ($payout, $conversion, $status): void {
        expect(fn () => app(UpdatePayoutStatus::class)->handle($payout, $status))
            ->toThrow(PayoutCompletionBlockedException::class, 'outside its owner scope');

        expect($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
            ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
            ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id);
    });

    OwnerContext::withOwner($ownerB, function () use ($foreign, $payout): void {
        expect($foreign->fresh()->affiliate_payout_id)->toBe($payout->id)
            ->and($foreign->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
    });
})->with(['completed', 'cancelled']);

test('manual payout creation refuses a substituted payee before reserving funds', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $other = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);

    expect(fn () => app(CreatePayout::class)->handle([$conversion->id], [
        'payee_type' => $other->getMorphClass(),
        'payee_id' => $other->id,
    ]))->toThrow(InvalidArgumentException::class, 'payee must match');

    expect($conversion->fresh()->affiliate_payout_id)->toBeNull()
        ->and(AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->where('currency', 'USD')->first()->available_minor)->toBe(5000);
});

test('completion refuses a substituted reservation payee', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $other = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    AffiliatePayout::query()->whereKey($payout->id)->update(['payee_id' => $other->id]);

    expect(fn () => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'payee does not match')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('manual payout selection rejects malformed conversion IDs before querying UUID columns', function (): void {
    expect(fn () => app(CreatePayout::class)->handle(['not-a-uuid']))
        ->toThrow(InvalidArgumentException::class, 'All conversions must be approved');
});

test('completion refuses a reservation whose operation no longer points to its payout', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    AffiliatePayoutOperation::query()->whereKey($payout->affiliate_payout_operation_id)->update(['affiliate_payout_id' => null]);

    expect(fn () => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'reservation')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('a cancelled payout reservation write rolls back the operation and funds and can retry', function (string $stage): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $balance = AffiliateBalance::query()->where('affiliate_id', $affiliate->id)->where('currency', 'USD')->firstOrFail();
    $veto = true;

    AffiliatePayoutOperation::saving(static function (AffiliatePayoutOperation $candidate) use ($stage, &$veto): bool {
        return ! ($veto && (($stage === 'operation' && ! $candidate->exists)
            || ($stage === 'reservation' && $candidate->exists && $candidate->isDirty('affiliate_payout_id'))));
    });
    AffiliatePayout::creating(static function () use ($stage, &$veto): bool {
        return ! ($veto && $stage === 'payout');
    });
    AffiliateBalance::saving(static function (AffiliateBalance $candidate) use ($stage, &$veto): bool {
        return ! ($veto && $stage === 'balance' && $candidate->isDirty('payout_sequence'));
    });

    expect(fn () => app(CreatePayout::class)->handle([$conversion->id]))
        ->toThrow(LogicException::class, 'cancelled')
        ->and(AffiliatePayout::query()->count())->toBe(0)
        ->and(AffiliatePayoutOperation::query()->count())->toBe(0)
        ->and($conversion->fresh()->affiliate_payout_id)->toBeNull()
        ->and($balance->fresh()->available_minor)->toBe(5000)
        ->and($balance->fresh()->payout_sequence)->toBe(0);

    $veto = false;
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    expect($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and($balance->fresh()->available_minor)->toBe(0)
        ->and($balance->fresh()->payout_sequence)->toBe(1);
})->with(['operation', 'payout', 'balance', 'reservation']);

test('a cancelled payout completion write preserves the reservation for retry', function (bool $reconcile, string $stage): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $veto = true;

    AffiliatePayout::saving(static function (AffiliatePayout $candidate) use ($stage, &$veto): bool {
        return ! ($veto && $stage === 'status' && $candidate->isDirty('status'));
    });
    AffiliatePayoutOperation::saving(static function (AffiliatePayoutOperation $candidate) use ($stage, &$veto): bool {
        return ! ($veto && $stage === 'operation' && $candidate->isDirty('status'));
    });
    AffiliatePayoutEvent::creating(static function () use ($stage, &$veto): bool {
        return ! ($veto && $stage === 'event');
    });

    $complete = fn () => $reconcile
        ? app(PayoutReconciliation::class)->reconcile($payout->id, 'completed', ['reference' => 'confirmed'])
        : app(UpdatePayoutStatus::class)->handle($payout, 'completed');

    expect($complete)->toThrow(LogicException::class, 'cancelled')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($payout->fresh()->paid_at)->toBeNull()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and(AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id)->status)->toBe('reserved');

    $veto = false;
    $complete();

    expect($payout->fresh()->status->equals(CompletedPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(PaidConversion::class))->toBeTrue();
})->with([false, true])->with(['status', 'operation', 'event']);

test('an operator assertion cannot settle a native payout without independent evidence', function (): void {
    app()->forgetInstance(PayoutSettlementVerifier::class);

    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'Independent payout settlement evidence')
        ->and(fn (): bool => app(PayoutReconciliation::class)->reconcile($payout->id, 'completed', ['reference' => 'unverified']))
        ->toThrow(PayoutCompletionBlockedException::class, 'Independent payout settlement evidence')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($payout->fresh()->settlement_confirmation_key)->toBeNull();
});

test('a bound settlement verifier that rejects evidence cannot settle a native payout', function (): void {
    $verifier = Mockery::mock(PayoutSettlementVerifier::class);
    $verifier->shouldReceive('verify')->andReturnNull();
    app()->instance(PayoutSettlementVerifier::class, $verifier);

    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'Independent payout settlement evidence')
        ->and(fn (): bool => app(PayoutReconciliation::class)->reconcile($payout->id, 'completed', ['reference' => 'rejected']))
        ->toThrow(PayoutCompletionBlockedException::class, 'Independent payout settlement evidence')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($payout->fresh()->settlement_confirmation_key)->toBeNull();
});

test('verified native payout settlement records immutable evidence and rejects its reassignment', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);

    $completed = app(UpdatePayoutStatus::class)->handle($payout, 'completed');

    expect($completed->status->equals(CompletedPayout::class))->toBeTrue()
        ->and($completed->settlement_confirmation_key)->not->toBeNull()
        ->and($completed->settlement_evidence['outcome'])->toBe('completed')
        ->and($completed->external_reference)->toBe('fixture-' . $payout->id)
        ->and(AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id)->provider_reference)->toBe($completed->external_reference)
        ->and($conversion->fresh()->status->equals(PaidConversion::class))->toBeTrue()
        ->and(fn (): bool => $completed->forceFill(['settlement_confirmation_key' => null])->save())
        ->toThrow(LogicException::class, 'settlement evidence is immutable');

    expect(fn (): bool => $completed->fresh()->update(['external_reference' => 'reassigned-reference']))
        ->toThrow(LogicException::class, 'settlement evidence is immutable');
});

test('native settlement rejects proof of a stale obligation snapshot', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $verifier = Mockery::mock(PayoutSettlementVerifier::class);
    $verifier->shouldReceive('verify')->once()->andReturnUsing(function (PayoutSettlementSubject $subject, string $outcome, ?string $reference) use ($payout): VerifiedPayoutSettlement {
        DB::table($payout->getTable())->where('id', $payout->id)->update(['external_reference' => 'changed-after-verification']);

        return new VerifiedPayoutSettlement($subject, $outcome, 'fixture', 'verified-tx', $reference ?? 'verified-reference', CarbonImmutable::now());
    });
    app()->instance(PayoutSettlementVerifier::class, $verifier);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'Independent payout settlement evidence')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('the same independent transaction cannot settle two payouts', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $first = recordCompletionGuardConversion($affiliate);
    $second = recordCompletionGuardConversion($affiliate);
    $payoutA = app(CreatePayout::class)->handle([$first->id]);
    $payoutB = app(CreatePayout::class)->handle([$second->id]);
    $verifier = Mockery::mock(PayoutSettlementVerifier::class);
    $verifier->shouldReceive('verify')->twice()->andReturnUsing(fn (PayoutSettlementSubject $subject, string $outcome, ?string $reference): VerifiedPayoutSettlement => new VerifiedPayoutSettlement($subject, $outcome, 'fixture', 'same-transaction', $reference ?? 'verified-reference', CarbonImmutable::now()));
    app()->instance(PayoutSettlementVerifier::class, $verifier);

    app(UpdatePayoutStatus::class)->handle($payoutA, 'completed');

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payoutB, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'already allocated')
        ->and($first->fresh()->status->equals(PaidConversion::class))->toBeTrue()
        ->and($second->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();
});

test('manual completion refuses settlement evidence contradicting the reserved provider reference', function (): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);
    $operation->update(['provider_reference' => 'known-reference']);
    $verifier = Mockery::mock(PayoutSettlementVerifier::class);
    $verifier->shouldReceive('verify')->once()->withArgs(fn (PayoutSettlementSubject $subject, string $outcome, ?string $reference): bool => $reference === 'known-reference')
        ->andReturnUsing(fn (PayoutSettlementSubject $subject, string $outcome): VerifiedPayoutSettlement => new VerifiedPayoutSettlement($subject, $outcome, 'fixture', 'conflicting-tx', 'different-reference', CarbonImmutable::now()));
    app()->instance(PayoutSettlementVerifier::class, $verifier);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))
        ->toThrow(PayoutCompletionBlockedException::class, 'Independent payout settlement evidence')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($operation->fresh()->provider_reference)->toBe('known-reference');
});

test('terminal status changes refuse contradictory stored provider references', function (string $status): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $payout->update(['external_reference' => 'payout-reference']);
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);
    $operation->update(['provider_reference' => 'operation-reference']);

    expect(fn (): object => app(UpdatePayoutStatus::class)->handle($payout, $status))
        ->toThrow(PayoutCompletionBlockedException::class, 'provider references conflict')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id)
        ->and($operation->fresh()->provider_reference)->toBe('operation-reference');
})->with(['completed', 'failed', 'cancelled']);

test('a reservation cannot discard or substitute its recorded provider identity', function (?string $replacement): void {
    $affiliate = createCompletionGuardAffiliate();
    $conversion = recordCompletionGuardConversion($affiliate);
    $payout = app(CreatePayout::class)->handle([$conversion->id]);
    $operation = AffiliatePayoutOperation::query()->findOrFail($payout->affiliate_payout_operation_id);
    $operation->update(['provider_reference' => 'accepted-provider-reference']);

    expect(fn (): bool => $operation->update(['provider_reference' => $replacement]))
        ->toThrow(LogicException::class, 'provider reference is immutable')
        ->and($operation->fresh()->provider_reference)->toBe('accepted-provider-reference')
        ->and($payout->fresh()->status->equals(PendingPayout::class))->toBeTrue()
        ->and($conversion->fresh()->affiliate_payout_id)->toBe($payout->id);
})->with([null, 'different-provider-reference']);

function versionedUplineGuardPair(): array
{
    $program = AffiliateProgram::create([
        'name' => 'Upline Guard',
        'slug' => 'upline-guard-' . uniqid(),
        'status' => 'active',
        'commission_type' => 'percentage',
        'default_commission_rate_basis_points' => 1000,
        'currency' => 'USD',
    ]);
    $admin = app(ProgramPolicyAdministration::class);
    $version = $admin->createDraft($program->id, [
        'commission_type' => 'percentage',
        'commission_value' => 1000,
        'maturity_days' => 0,
    ]);
    $admin->activate($version, CarbonImmutable::now()->subDays(90));

    $baseAffiliate = createCompletionGuardAffiliate();
    $uplineAffiliate = createCompletionGuardAffiliate();
    $attributes = [
        'affiliate_program_id' => $program->id,
        'program_policy_version_id' => $version,
        'external_reference' => 'UPLINE-GUARD-' . uniqid(),
        'value_minor' => 50000,
        'commission_currency' => 'USD',
        'status' => ApprovedConversion::class,
        'occurred_at' => CarbonImmutable::now()->subDays(60),
        'mature_at' => CarbonImmutable::now()->subDays(60),
    ];
    $base = AffiliateConversion::create($attributes + [
        'affiliate_id' => $baseAffiliate->id,
        'affiliate_code' => $baseAffiliate->code,
        'commission_minor' => 5000,
    ]);
    $upline = AffiliateConversion::create($attributes + [
        'affiliate_id' => $uplineAffiliate->id,
        'affiliate_code' => $uplineAffiliate->code,
        'commission_minor' => 1000,
        'channel' => 'upline',
        'metadata' => ['base_conversion' => $base->id],
    ]);
    app(ApplyConversionAccounting::class)->handle($base);
    app(ApplyConversionAccounting::class)->handle($upline);

    return [$base, $upline];
}

test('base hold blocks upline reservation and open upline payout blocks base mutation', function (): void {
    [$base, $upline] = versionedUplineGuardPair();
    $qualification = app(ConversionQualification::class);
    expect(fn () => $upline->fresh()->update(['metadata' => ['base_conversion' => (string) Str::uuid()]]))
        ->toThrow(LogicException::class, 'upline obligation identity');
    $qualification->placeHold($base->id, 'investigation');

    expect(fn () => app(CreatePayout::class)->handle([$upline->id]))->toThrow(InvalidArgumentException::class);
    $qualification->releaseHold($base->id);
    $payout = app(CreatePayout::class)->handle([$upline->id]);

    expect(fn () => $qualification->placeHold($base->id, 'investigation'))->toThrow(InvalidArgumentException::class, 'reserved by open payout')
        ->and(fn () => app(ReverseAffiliateConversion::class)->handle($base, 'chargeback'))->toThrow(InvalidArgumentException::class, 'reserved by open payout')
        ->and(fn () => app(VoidAffiliateConversion::class)->handle($base, 'fraud'))->toThrow(InvalidArgumentException::class, 'reserved by open payout')
        ->and(fn () => app(ConversionAdministration::class)->transition($base->id, 'rejected'))->toThrow(InvalidArgumentException::class, 'reserved by open payout')
        ->and($base->fresh()->status->equals(ApprovedConversion::class))->toBeTrue()
        ->and($upline->fresh()->affiliate_payout_id)->toBe($payout->id);

    app(UpdatePayoutStatus::class)->handle($payout, 'cancelled');
    app(ConversionAdministration::class)->transition($base->id, 'rejected');

    expect($base->fresh()->status->equals(RejectedConversion::class))->toBeTrue()
        ->and($upline->fresh()->status->equals(ReversedConversion::class))->toBeTrue()
        ->and(AffiliateBalance::query()->where('affiliate_id', $upline->affiliate_id)->where('currency', 'USD')->sole()->available_minor)->toBe(0);
});

test('payout completion rechecks a versioned upline obligation and paid upline reversal claws back once', function (): void {
    [$base, $upline] = versionedUplineGuardPair();
    $payout = app(CreatePayout::class)->handle([$upline->id]);

    DB::table($base->getTable())->where('id', $base->id)->update([
        'metadata' => json_encode(['maturity_hold_reason' => 'out of band'], JSON_THROW_ON_ERROR),
    ]);
    expect(fn () => app(UpdatePayoutStatus::class)->handle($payout, 'completed'))->toThrow(PayoutCompletionBlockedException::class, 'maturity hold')
        ->and($upline->fresh()->status->equals(ApprovedConversion::class))->toBeTrue();

    DB::table($base->getTable())->where('id', $base->id)->update(['metadata' => null]);
    app(UpdatePayoutStatus::class)->handle($payout, 'completed');
    expect($upline->fresh()->status->equals(PaidConversion::class))->toBeTrue();

    app(ReverseAffiliateConversion::class)->handle($base, 'chargeback');
    app(ReverseAffiliateConversion::class)->handle($base, 'retry');

    expect($upline->fresh()->status->equals(ReversedConversion::class))->toBeTrue()
        ->and(AffiliateConversion::query()->where('parent_conversion_id', $upline->id)->where('conversion_type', 'reversal')->count())->toBe(1)
        ->and(AffiliateBalance::query()->where('affiliate_id', $upline->affiliate_id)->where('currency', 'USD')->sole()->available_minor)->toBe(-1000);
});
