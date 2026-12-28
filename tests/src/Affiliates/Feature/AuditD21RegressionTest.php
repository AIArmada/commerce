<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Actions\CreateTrackingLink;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAccess;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaimAction;
use AIArmada\Affiliates\Features\Attribution\Api\ConversionEvidenceClaims;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentAdministration;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentReader;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Http\Controllers\ConversionEvidenceClaimController;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Http\ResolvePublicAffiliateReferralContext;
use AIArmada\Affiliates\Features\Attribution\EntryPoints\Middleware\CaptureAffiliateReferralFromPath;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateCustomerAssignment;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function d21Affiliate(string $code): Affiliate
{
    return Affiliate::create([
        'code' => $code,
        'name' => 'D21 ' . $code,
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
}

/** @return array<string, string> */
function d21Consent(): array
{
    return [
        'given_at' => CarbonImmutable::now()->subDay()->toIso8601String(),
        'source' => 'checkout',
    ];
}

test('path referral redirects without a tracking cookie when visit tracking rejects attribution', function (): void {
    $affiliate = d21Affiliate('D21-BLOCK-' . Str::upper(Str::random(6)));
    $cookieName = (string) config('affiliates.cookies.name', 'affiliate_session');

    config([
        'affiliates.tracking.ip_rate_limit.enabled' => true,
        'affiliates.tracking.ip_rate_limit.max' => 1,
        'affiliates.tracking.ip_rate_limit.decay_minutes' => 30,
    ]);

    $this->get('/r/' . $affiliate->code . '?utm_source=news')
        ->assertRedirect(url('/?utm_source=news'))
        ->assertCookie($cookieName);

    $blocked = $this->get('/r/' . $affiliate->code . '?utm_source=news');

    $blocked->assertRedirect(url('/?utm_source=news'))
        ->assertCookieMissing($cookieName);

    expect(AffiliateAttribution::query()->where('affiliate_code', $affiliate->code)->count())->toBe(1);
});

test('public referral path configuration drives capture redirects and entry urls', function (): void {
    config()->set('affiliates.public_pages.route.path', 'go/{affiliateCode}');
    $affiliate = d21Affiliate('D21-PATH-' . Str::upper(Str::random(6)));

    $this->get('/offers/spring/go/' . $affiliate->code . '?sort=new')
        ->assertRedirect(url('/offers/spring?sort=new'))
        ->assertCookie((string) config('affiliates.cookies.name', 'affiliate_session'));

    expect(AffiliateAttribution::query()->where('affiliate_code', $affiliate->code)->count())->toBe(1);

    $request = Request::create('/?aff=' . $affiliate->code, 'GET');
    app()->instance('request', $request);
    $context = app(ResolvePublicAffiliateReferralContext::class)->handle($request);

    expect($context)->not()->toBeNull()
        ->and($context['entry_url'])->toBe(url('/go/' . $affiliate->code));

    $unmatched = app(CaptureAffiliateReferralFromPath::class)->handle(
        Request::create('/r/' . $affiliate->code, 'GET'),
        fn () => response('next'),
    );

    expect($unmatched->getContent())->toBe('next');
});

test('malformed conversion evidence claim identifiers resolve as not found', function (): void {
    Route::get('/d21/claims/{scope}/{claim}', [ConversionEvidenceClaimController::class, 'show']);

    OwnerContext::withOwner(null, function (): void {
        $this->getJson('/d21/claims/merchant-1/not-a-uuid')->assertNotFound();

        $claims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();

        expect(fn () => $claims->read('merchant-1', 'not-a-uuid'))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $claims->history('merchant-1', 'not-a-uuid'))->toThrow(ModelNotFoundException::class)
            ->and(fn () => $claims->transition('merchant-1', 'not-a-uuid', ConversionEvidenceClaimAction::Reject, 'reject-ref', 1, reasonCode: 'invalid', appealDeadline: $deadline))->toThrow(ModelNotFoundException::class);
    });
});

test('claim pagination batch loads latest events without per claim queries', function (): void {
    OwnerContext::withOwner(null, function (): void {
        $actor = 'customer';
        $access = Mockery::mock(ConversionEvidenceClaimAccess::class);
        $access->shouldReceive('actorReference')->andReturnUsing(function (string $scope, string $operation, ?string $claimant) use (&$actor): ?string {
            if ($scope !== 'merchant-1') {
                return null;
            }

            return match ($operation) {
                'submit', 'list_own' => $actor === 'customer' ? $actor : null,
                'merchant_confirm' => $actor === 'merchant' ? $actor : null,
                'read' => $claimant === $actor ? $actor : null,
                default => null,
            };
        });
        app()->instance(ConversionEvidenceClaimAccess::class, $access);

        $claims = app(ConversionEvidenceClaims::class);
        $deadline = CarbonImmutable::now()->addDay();
        $ids = [];

        for ($i = 0; $i < 6; $i++) {
            $ids[] = $claims->submit('merchant-1', 'invoice-' . $i, 'service_paid', 5000 + $i, 'MYR', 'receipt-' . $i, 'submission-' . $i, $deadline)->id;
        }

        $actor = 'merchant';
        $confirmed = $claims->transition('merchant-1', $ids[0], ConversionEvidenceClaimAction::MerchantConfirm, 'confirm-batch', 1, 'merchant-receipt');
        expect($confirmed->status)->toBe('merchant_confirmed');

        $actor = 'customer';
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();
        $records = $claims->listOwn('merchant-1');
        $queries = collect($connection->getQueryLog());
        $connection->disableQueryLog();

        $eventQueries = $queries
            ->filter(static fn (array $query): bool => str_contains($query['query'], 'conversion_evidence_claim_events'))
            ->count();
        $confirmedRecord = collect($records)->firstWhere('id', $ids[0]);

        expect($records)->toHaveCount(6)
            ->and($eventQueries)->toBe(1)
            ->and($confirmedRecord?->status)->toBe('merchant_confirmed')
            ->and($confirmedRecord?->version)->toBe(2);
    });
});

test('active customer assignment lookup filters unusable history in SQL', function (): void {
    $affiliate = d21Affiliate('D21-ASSIGN-' . Str::upper(Str::random(6)));
    $customerId = 'd21-customer-' . Str::lower(Str::random(8));
    $consent = d21Consent();
    $activeId = app(CustomerAssignmentAdministration::class)->assign(
        (string) $affiliate->getKey(),
        null,
        'user',
        $customerId,
        ['consent' => $consent],
    );
    $historyIds = [];

    $expired = new AffiliateCustomerAssignment;
    $expired->forceFill([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => null,
        'customer_type' => 'user',
        'customer_id' => $customerId,
        'status' => 'expired',
        'assigned_at' => CarbonImmutable::now()->subDays(3),
        'expires_at' => CarbonImmutable::now()->subDay(),
        'conversion_limit' => null,
        'conversions_used' => 0,
        'consent' => $consent,
    ])->save();
    $historyIds[] = (string) $expired->getKey();

    $terminated = new AffiliateCustomerAssignment;
    $terminated->forceFill([
        'affiliate_id' => (string) $affiliate->getKey(),
        'program_id' => null,
        'customer_type' => 'user',
        'customer_id' => $customerId,
        'status' => 'terminated',
        'assigned_at' => CarbonImmutable::now()->subDays(3),
        'expires_at' => null,
        'terminated_at' => CarbonImmutable::now()->subDay(),
        'termination_reason' => 'd21 history',
        'conversion_limit' => null,
        'conversions_used' => 0,
        'consent' => $consent,
    ])->save();
    $historyIds[] = (string) $terminated->getKey();

    $connection = DB::connection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();
    $record = app(CustomerAssignmentReader::class)->activeFor('user', $customerId, null);
    $queries = collect($connection->getQueryLog());
    $connection->disableQueryLog();

    $table = (string) config('affiliates.database.tables.customer_assignments', 'affiliate_customer_assignments');
    $assignmentQuery = $queries->first(static fn (array $query): bool => str_contains($query['query'], $table) && str_contains($query['query'], 'customer_id'));

    expect($record?->id)->toBe($activeId)
        ->and($record?->id)->not->toBeIn($historyIds)
        ->and($assignmentQuery)->not->toBeNull()
        ->and($assignmentQuery['query'])->toContain('"assigned_at"')
        ->and($assignmentQuery['query'])->toContain('"status"')
        ->and($assignmentQuery['query'])->toContain('"expires_at"')
        ->and($assignmentQuery['query'])->toContain('"terminated_at"')
        ->and($assignmentQuery['query'])->toContain('"conversion_limit"')
        ->and($assignmentQuery['query'])->toContain('"conversions_used"');
});

test('tracking link creation reports duplicate custom slugs as validation errors', function (): void {
    config(['affiliates.links.allowed_hosts' => ['example.test']]);
    $first = d21Affiliate('D21-SLUG-A-' . Str::upper(Str::random(4)));
    $second = d21Affiliate('D21-SLUG-B-' . Str::upper(Str::random(4)));
    $slug = 'd21slug' . Str::lower(Str::random(8));
    $creator = app(CreateTrackingLink::class);

    $link = $creator->handle((string) $first->getKey(), 'https://example.test/first', ['custom_slug' => $slug]);

    $thrown = null;

    try {
        $creator->handle((string) $second->getKey(), 'https://example.test/second', ['custom_slug' => $slug]);
    } catch (ValidationException $exception) {
        $thrown = $exception;
    }

    expect($link->custom_slug)->toBe($slug)
        ->and($thrown)->toBeInstanceOf(ValidationException::class)
        ->and($thrown?->errors())->toHaveKey('custom_slug')
        ->and(AffiliateLink::query()->where('custom_slug', $slug)->count())->toBe(1);
});
