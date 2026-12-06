<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\Affiliates\Features\Support\Models\AffiliateSupportTicket;
use AIArmada\Affiliates\Features\Tax\Models\AffiliateTaxDocument;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

it('scopes affiliate-derived rows by affiliate_id through the affiliate owner scope', function (): void {
    config()->set('affiliates.owner.enabled', true);
    config()->set('affiliates.owner.include_global', false);
    config()->set('affiliates.owner.auto_assign_on_create', false);

    $ownerA = AffiliateIdOwnerScopingTestOwner::create(['name' => 'Owner A']);
    $ownerB = AffiliateIdOwnerScopingTestOwner::create(['name' => 'Owner B']);

    $setOwner = function (?Model $owner): void {
        app()->instance(OwnerResolverInterface::class, new class($owner) implements OwnerResolverInterface
        {
            public function __construct(
                private readonly ?Model $owner,
            ) {}

            public function resolve(): ?RecordReference
            {
                return EloquentRecordReference::fromModel($this->owner);
            }
        });
    };

    $setOwner($ownerA);

    $affiliateA = new Affiliate([
        'code' => 'AFF-REL-A',
        'name' => 'Affiliate A',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);
    $affiliateA->forceFill([
        'owner_type' => $ownerA->getMorphClass(),
        'owner_id' => $ownerA->getKey(),
    ]);
    $affiliateA->save();

    $setOwner($ownerB);

    $affiliateB = new Affiliate([
        'code' => 'AFF-REL-B',
        'name' => 'Affiliate B',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]);
    $affiliateB->forceFill([
        'owner_type' => $ownerB->getMorphClass(),
        'owner_id' => $ownerB->getKey(),
    ]);
    $affiliateB->save();

    $setOwner($ownerA);

    $program = AffiliateProgram::create([
        'name' => 'Global Program',
        'slug' => 'global-program',
        'status' => 'active',
        'is_public' => true,
        'requires_approval' => false,
        'default_commission_rate_basis_points' => 1000,
        'commission_type' => 'percentage',
        'cookie_lifetime_days' => 30,
    ]);

    $setOwner($ownerA);

    AffiliateProgramMembership::create([
        'affiliate_id' => $affiliateA->getKey(),
        'program_id' => $program->getKey(),
        'status' => 'approved',
        'applied_at' => now(),
        'approved_at' => now(),
    ]);

    $setOwner($ownerB);

    AffiliateProgramMembership::create([
        'affiliate_id' => $affiliateB->getKey(),
        'program_id' => $program->getKey(),
        'status' => 'approved',
        'applied_at' => now(),
        'approved_at' => now(),
    ]);

    $setOwner($ownerA);

    AffiliateLink::create([
        'affiliate_id' => $affiliateA->getKey(),
        'program_id' => $program->getKey(),
        'destination_url' => 'https://example.com/a',
        'tracking_url' => 'https://example.com/t/a',
        'is_active' => true,
    ]);

    $setOwner($ownerB);

    AffiliateLink::create([
        'affiliate_id' => $affiliateB->getKey(),
        'program_id' => $program->getKey(),
        'destination_url' => 'https://example.com/b',
        'tracking_url' => 'https://example.com/t/b',
        'is_active' => true,
    ]);

    $setOwner($ownerA);

    AffiliateSupportTicket::create([
        'affiliate_id' => $affiliateA->getKey(),
        'subject' => 'A ticket',
        'category' => 'general',
        'priority' => 'normal',
        'status' => 'open',
    ]);

    $setOwner($ownerB);

    AffiliateSupportTicket::create([
        'affiliate_id' => $affiliateB->getKey(),
        'subject' => 'B ticket',
        'category' => 'general',
        'priority' => 'normal',
        'status' => 'open',
    ]);

    $setOwner($ownerA);

    AffiliateTaxDocument::create([
        'affiliate_id' => $affiliateA->getKey(),
        'document_type' => '1099-NEC',
        'tax_year' => 2025,
        'status' => 'pending',
        'total_amount_minor' => 60000,
        'currency' => 'USD',
    ]);

    $setOwner($ownerB);

    AffiliateTaxDocument::create([
        'affiliate_id' => $affiliateB->getKey(),
        'document_type' => '1099-NEC',
        'tax_year' => 2025,
        'status' => 'pending',
        'total_amount_minor' => 60000,
        'currency' => 'USD',
    ]);

    $setOwner($ownerA);

    expect(AffiliateLink::query()->count())->toBe(1)
        ->and(AffiliateSupportTicket::query()->count())->toBe(1)
        ->and(AffiliateTaxDocument::query()->count())->toBe(1)
        ->and(AffiliateProgramMembership::query()->count())->toBe(1);

    $setOwner($ownerB);

    expect(AffiliateLink::query()->count())->toBe(1)
        ->and(AffiliateSupportTicket::query()->count())->toBe(1)
        ->and(AffiliateTaxDocument::query()->count())->toBe(1)
        ->and(AffiliateProgramMembership::query()->count())->toBe(1);

    $globalAffiliate = OwnerContext::withOwner(null, fn (): Affiliate => Affiliate::create([
        'code' => 'AFF-REL-GLOBAL',
        'name' => 'Global Affiliate',
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 500,
        'currency' => 'USD',
    ]));

    OwnerContext::withOwner(null, fn (): AffiliateLink => AffiliateLink::create([
        'affiliate_id' => $globalAffiliate->getKey(),
        'destination_url' => 'https://example.com/global',
        'tracking_url' => 'https://example.com/t/global',
    ]));

    $setOwner($ownerA);

    expect(AffiliateLink::query()->forAffiliateOwner($ownerB)->pluck('affiliate_id')->all())
        ->toBe([$affiliateB->getKey()])
        ->and(AffiliateLink::query()->forAffiliateOwner($ownerA, includeGlobal: true)->pluck('affiliate_id')->all())
        ->toEqualCanonicalizing([$affiliateA->getKey(), $globalAffiliate->getKey()])
        ->and(AffiliateLink::query()->forAffiliateOwner(null)->pluck('affiliate_id')->all())
        ->toBe([$globalAffiliate->getKey()])
        ->and(AffiliateLink::query()->forAffiliateOwner($ownerA)->where('affiliate_id', $affiliateB->getKey())->exists())
        ->toBeFalse()
        ->and(AffiliateLink::query()->pluck('affiliate_id')->all())
        ->toBe([$affiliateA->getKey()]);
});

class AffiliateIdOwnerScopingTestOwner extends Model
{
    use HasUuids;

    public $incrementing = false;

    protected $table = 'test_products';

    protected $guarded = [];

    protected $keyType = 'string';
}
