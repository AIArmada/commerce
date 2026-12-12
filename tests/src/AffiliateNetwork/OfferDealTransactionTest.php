<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Enrollment\Actions\UpsertOfferDeal;
use AIArmada\AffiliateNetwork\Features\Enrollment\Models\AffiliateOfferDeal;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('serializes an empty-set offer deal upsert across two PostgreSQL sessions', function (): void {
    $offer = AffiliateOffer::factory()->create();
    $affiliateId = (string) Str::uuid();
    $first = DB::connection();
    $original = DB::getDefaultConnection();
    expect($first->transactionLevel())->toBe(0);
    $configuration = $first->getConfig();
    unset($configuration['name']);
    config()->set('database.connections.deal_round4_competing', $configuration);

    $second = DB::connection('deal_round4_competing');
    expect($second->getName())->toBe('deal_round4_competing')
        ->and($second === $first)->toBeFalse();
    $second->statement("SET lock_timeout = '500ms'");

    try {
        $first->beginTransaction();
        $deal = app(UpsertOfferDeal::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100]);

        DB::setDefaultConnection('deal_round4_competing');
        expect(fn () => app(UpsertOfferDeal::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 200]))
            ->toThrow(QueryException::class, '55P03')
            ->and(AffiliateOfferDeal::query()->where('offer_id', $offer->id)->where('affiliate_id', $affiliateId)->count())->toBe(0);

        $first->commit();

        $updated = app(UpsertOfferDeal::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 200]);
        expect($updated->id)->toBe($deal->id)
            ->and($updated->rate_base_bp)->toBe(200)
            ->and(AffiliateOfferDeal::query()->where('offer_id', $offer->id)->where('affiliate_id', $affiliateId)->count())->toBe(1);
    } finally {
        while ($first->transactionLevel() > 0) {
            $first->rollBack();
        }

        DB::setDefaultConnection($original);
        DB::purge('deal_round4_competing');
    }
});

it('rejects a tenant deal upsert against a global offer even when global reads are enabled', function (): void {
    config(['affiliate-network.owner.enabled' => true, 'affiliate-network.owner.include_global' => true]);
    $owner = User::factory()->create();
    $offer = OwnerContext::withOwner(null, fn () => AffiliateOffer::factory()->create());
    $affiliateId = (string) Str::uuid();

    expect(fn () => OwnerContext::withOwner($owner, fn () => app(UpsertOfferDeal::class)->execute($offer->id, $affiliateId, ['rate_base_bp' => 100])))
        ->toThrow(ModelNotFoundException::class)
        ->and(AffiliateOfferDeal::query()->withoutGlobalScopes()->where('offer_id', $offer->id)->where('affiliate_id', $affiliateId)->exists())->toBeFalse();
});
