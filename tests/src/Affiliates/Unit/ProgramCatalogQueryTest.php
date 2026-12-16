<?php

declare(strict_types=1);

use AIArmada\Affiliates\Contracts\PromotableProviderInterface;
use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Enums\ProgramStatus;
use AIArmada\Affiliates\Enums\ProgramVisibility;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCatalogReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRulePreview;
use AIArmada\Affiliates\Features\Commissions\Api\VolumeTierReader;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\Affiliates\Features\Programs\Queries\ProgramCatalogQuery;
use AIArmada\Affiliates\Support\Catalog\CallbackPromotableProvider;
use AIArmada\Affiliates\Support\Catalog\PromotableRegistry;
use Carbon\CarbonImmutable;

beforeEach(function (): void {
    $this->registry = new PromotableRegistry;
    $this->registry->register(new class implements PromotableProviderInterface
    {
        /** @var list<array{subject_key: string, title: string, url: string, amount_minor: int, currency: string, context: array<string, mixed>}> */
        private array $items = [
            ['subject_key' => 'SKU-1001', 'title' => 'Pro Plan', 'url' => 'https://site/x/sku-1001', 'amount_minor' => 9900, 'currency' => 'MYR', 'context' => ['product_id' => 'SKU-1001', 'category' => 'subs']],
            ['subject_key' => 'SKU-1002', 'title' => 'Basic', 'url' => 'https://site/x/sku-1002', 'amount_minor' => 4900, 'currency' => 'MYR', 'context' => ['product_id' => 'SKU-1002', 'category' => 'subs']],
        ];

        public function type(): string
        {
            return 'product';
        }

        public function manifest(?string $programId = null): array
        {
            return [
                'revision' => hash('sha256', json_encode($this->items, JSON_THROW_ON_ERROR)),
                'total' => count($this->items),
            ];
        }

        public function page(?string $programId = null, ?string $afterSubjectKey = null, int $limit = 100): array
        {
            $rows = array_values(array_filter(
                $this->items,
                static fn (array $item): bool => $afterSubjectKey === null || strcmp($item['subject_key'], $afterSubjectKey) > 0,
            ));

            return array_slice($rows, 0, max(1, $limit));
        }
    });

    $this->service = new ProgramCatalogQuery(app(CommissionRulePreview::class), $this->registry, app(VolumeTierReader::class), app(CommissionCatalogReader::class));

    $this->program = AffiliateProgram::create([
        'name' => 'Catalog Program',
        'slug' => 'catalog-program-' . uniqid(),
        'status' => ProgramStatus::Active,
        'visibility' => ProgramVisibility::Public,
        'requires_approval' => false,
        'commission_type' => CommissionType::Percentage,
        'default_commission_rate_basis_points' => 1000,
        'cookie_lifetime_days' => 30,
    ]);
});

describe('ProgramCatalogQuery', function (): void {
    test('falls back to program default when no rules match', function (): void {
        $snapshot = $this->service->previewById((string) $this->program->getKey())->payload;

        expect($snapshot['program_id'])->toBe((string) $this->program->getKey());
        expect($snapshot['subjects'])->toHaveCount(2);
        expect($snapshot['subjects'][0]['effective']['rate_bp'])->toBe(1000);
        expect($snapshot['subjects'][0]['effective']['applied_rule_ids'])->toBe([]);
    });

    test('product rule wins over program default', function (): void {
        AffiliateCommissionRule::create([
            'program_id' => $this->program->getKey(),
            'name' => 'Pro plan boost',
            'rule_type' => CommissionRuleType::Product,
            'priority' => 90,
            'conditions' => ['product_id' => ['in' => ['SKU-1001']]],
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 1500,
            'is_active' => true,
        ]);

        $snapshot = $this->service->previewById((string) $this->program->getKey())->payload;
        $byKey = collect($snapshot['subjects'])->keyBy('subject_key');

        expect($byKey['SKU-1001']['effective']['rate_bp'])->toBe(1500);
        expect($byKey['SKU-1001']['effective']['applied_rule_ids'])->toHaveCount(1);
        expect($byKey['SKU-1002']['effective']['rate_bp'])->toBe(1000);
    });

    test('volume and promotions are listed separately, never folded', function (): void {
        $usesBefore = AffiliateCommissionPromotion::query()->count();

        AffiliateVolumeTier::create([
            'program_id' => $this->program->getKey(),
            'name' => 'High volume',
            'min_volume_minor' => 100000,
            'commission_rate_basis_points' => 1800,
            'period' => 'monthly',
        ]);

        AffiliateCommissionPromotion::create([
            'program_id' => $this->program->getKey(),
            'name' => 'Spring',
            'bonus_type' => 'percentage',
            'bonus_value' => 500,
            'starts_at' => CarbonImmutable::now()->subDay(),
            'ends_at' => CarbonImmutable::now()->addDay(),
        ]);

        $snapshot = $this->service->previewById((string) $this->program->getKey())->payload;

        expect($snapshot['subjects'][0]['effective']['rate_bp'])->toBe(1000);
        expect($snapshot['variable_extras']['volume_tiers'])->toHaveCount(1);
        expect($snapshot['variable_extras']['promotions'])->toHaveCount(1);
        expect(AffiliateCommissionPromotion::query()->count())->toBe($usesBefore + 1);
        expect(AffiliateCommissionPromotion::query()->sum('current_uses'))->toBe(0);
    });

    test('snapshot and every subject page share one canonical revision and keyset total', function (): void {
        $programId = (string) $this->program->getKey();
        $snapshot = $this->service->snapshotById($programId)->payload;
        $first = $this->service->subjectsPage($programId, null, 1);

        expect($snapshot['revision'])->toBe($first['revision'])
            ->and($first['total'])->toBe(2)
            ->and($first['complete'])->toBeFalse()
            ->and($first['has_more'])->toBeTrue()
            ->and($first['next_cursor'])->not->toBeNull()
            ->and($first['data'])->toHaveCount(1);

        $second = $this->service->subjectsPage($programId, $first['next_cursor'], 1);

        expect($second['revision'])->toBe($first['revision'])
            ->and($second['total'])->toBe(2)
            ->and($second['complete'])->toBeTrue()
            ->and($second['has_more'])->toBeFalse()
            ->and($second['next_cursor'])->toBeNull()
            ->and($second['data'][0]['subject_key'])->toBe('SKU-1002');

        $rule = AffiliateCommissionRule::create([
            'program_id' => $programId,
            'name' => 'Revision rule',
            'rule_type' => CommissionRuleType::Product,
            'priority' => 1,
            'conditions' => ['product_id' => ['in' => ['SKU-1001']]],
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 2000,
            'is_active' => true,
        ]);

        $ruleRevision = $this->service->subjectsPage($programId, null, 1)['revision'];

        expect($ruleRevision)->not->toBe($first['revision']);

        $rule->forceFill(['commission_value' => 2500])->save();
        $changedRuleRevision = $this->service->subjectsPage($programId, null, 1)['revision'];

        expect($changedRuleRevision)->not->toBe($ruleRevision);

        AffiliateProgramCreative::create([
            'program_id' => $programId,
            'type' => 'text_link',
            'name' => 'Creative one',
            'destination_url' => 'https://site/landing',
            'tracking_code' => 'CREATIVE-1',
        ]);
        $creativeRevision = $this->service->subjectsPage($programId, null, 1)['revision'];

        expect($creativeRevision)->not->toBe($changedRuleRevision);

        $program = AffiliateProgram::query()->findOrFail($programId);
        app(ProgramPolicyAdministration::class)->createDraft($programId, [
            'commission_type' => 'percentage',
            'commission_value' => 1200,
        ]);
        $policyRevision = $this->service->subjectsPage($programId, null, 1)['revision'];

        expect($policyRevision)->not->toBe($creativeRevision)
            ->and($this->service->snapshotById((string) $program->getKey())->payload['revision'])->toBe($policyRevision);
    });

    test('bounded provider pages and safe-partial unattested source', function (): void {
        $programId = (string) $this->program->getKey();
        $limits = [];
        $registry = new PromotableRegistry;
        $registry->register(new class($limits) implements PromotableProviderInterface
        {
            /** @param array<int, int> $limits */
            public function __construct(private array &$limits) {}

            public function type(): string
            {
                return 'product';
            }

            public function manifest(?string $programId = null): array
            {
                return ['revision' => 'provider-rev-1', 'total' => 3];
            }

            public function page(?string $programId = null, ?string $afterSubjectKey = null, int $limit = 100): array
            {
                $this->limits[] = $limit;
                $items = [
                    ['subject_key' => 'A', 'title' => 'A', 'url' => '/a'],
                    ['subject_key' => 'B', 'title' => 'B', 'url' => '/b'],
                    ['subject_key' => 'C', 'title' => 'C', 'url' => '/c'],
                ];

                return array_slice(array_values(array_filter(
                    $items,
                    static fn (array $item): bool => $afterSubjectKey === null || strcmp($item['subject_key'], $afterSubjectKey) > 0,
                )), 0, $limit);
            }
        });

        $service = new ProgramCatalogQuery(app(CommissionRulePreview::class), $registry, app(VolumeTierReader::class), app(CommissionCatalogReader::class));
        $page = $service->subjectsPage($programId, null, 1);

        expect(array_sum($limits))->toBeLessThanOrEqual(2)
            ->and($page['data'])->toHaveCount(1)
            ->and($page['total'])->toBe(3)
            ->and($page['complete'])->toBeFalse();

        $partialRegistry = new PromotableRegistry;
        $partialRegistry->register(new class implements PromotableProviderInterface
        {
            public function type(): string
            {
                return 'product';
            }

            public function manifest(?string $programId = null): array
            {
                return ['revision' => null, 'total' => null];
            }

            public function page(?string $programId = null, ?string $afterSubjectKey = null, int $limit = 100): array
            {
                return array_slice([
                    ['subject_key' => 'A', 'title' => 'A', 'url' => '/a'],
                    ['subject_key' => 'B', 'title' => 'B', 'url' => '/b'],
                ], 0, max(1, $limit));
            }
        });
        $partialService = new ProgramCatalogQuery(app(CommissionRulePreview::class), $partialRegistry, app(VolumeTierReader::class), app(CommissionCatalogReader::class));
        $partialPage = $partialService->subjectsPage($programId, null, 1);

        expect($partialPage['complete'])->toBeFalse()
            ->and($partialPage['has_more'])->toBeFalse()
            ->and($partialPage['next_cursor'])->toBeNull()
            ->and($partialPage['data'])->toHaveCount(1)
            ->and($partialService->snapshotById($programId)->payload['revision'])->toBe($partialPage['revision']);
    });

    test('fallback rule subjects page with canonical revision', function (): void {
        $programId = (string) $this->program->getKey();
        AffiliateCommissionRule::create([
            'program_id' => $programId,
            'name' => 'Category rule',
            'rule_type' => CommissionRuleType::Category,
            'priority' => 5,
            'conditions' => ['category' => ['in' => ['CAT-B', 'CAT-A']]],
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 500,
            'is_active' => true,
        ]);
        AffiliateCommissionRule::create([
            'program_id' => $programId,
            'name' => 'Product rule',
            'rule_type' => CommissionRuleType::Product,
            'priority' => 4,
            'conditions' => ['product_id' => ['in' => ['SKU-Z']]],
            'commission_type' => CommissionType::Percentage,
            'commission_value' => 600,
            'is_active' => true,
        ]);

        $emptyRegistry = new PromotableRegistry;
        $service = new ProgramCatalogQuery(app(CommissionRulePreview::class), $emptyRegistry, app(VolumeTierReader::class), app(CommissionCatalogReader::class));
        $first = $service->subjectsPage($programId, null, 2);
        $second = $service->subjectsPage($programId, $first['next_cursor'], 2);

        expect($first['revision'])->toBe($second['revision'])
            ->and($first['total'])->toBe(3)
            ->and($first['complete'])->toBeFalse()
            ->and($second['complete'])->toBeTrue()
            ->and(array_column($first['data'], 'subject_key'))->toBe(['CAT-A', 'CAT-B'])
            ->and($second['data'][0]['subject_key'])->toBe('SKU-Z')
            ->and($service->snapshotById($programId)->payload['revision'])->toBe($first['revision']);
    });
});

test('callback promotable provider delegates type manifest and bounded page', function (): void {
    $provider = new CallbackPromotableProvider(
        'product',
        static fn (?string $programId): array => ['revision' => 'rev-' . $programId, 'total' => 1],
        static fn (?string $programId, ?string $afterKey, int $limit): array => $afterKey === null && $limit >= 1
            ? [['subject_key' => 'SKU-1', 'title' => 'Item', 'url' => '/sku-1', 'program' => $programId]]
            : [],
    );

    expect($provider->type())->toBe('product')
        ->and($provider->manifest('prog-1'))->toBe(['revision' => 'rev-prog-1', 'total' => 1])
        ->and($provider->page('prog-1', null, 1))->toBe([['subject_key' => 'SKU-1', 'title' => 'Item', 'url' => '/sku-1', 'program' => 'prog-1']]);
});

test('published snapshots exclude private programs while owner-scoped previews remain available', function (): void {
    $this->program->update(['visibility' => ProgramVisibility::Private]);

    expect($this->service->snapshotById((string) $this->program->getKey()))->toBeNull()
        ->and($this->service->mirrorableProgramIds())->not->toContain((string) $this->program->getKey())
        ->and($this->service->previewById((string) $this->program->getKey())->programId)->toBe((string) $this->program->getKey());
});
