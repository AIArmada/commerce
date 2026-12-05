<?php

declare(strict_types=1);

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionTemplateAdministration;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionTemplateReader;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionTemplate;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

describe('AffiliateCommissionTemplate Model', function (): void {
    it('can be created with required fields', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'Standard Commission',
            'slug' => 'standard-commission',
            'is_default' => false,
            'is_active' => true,
            'rules' => [
                'commission_rules' => [],
                'volume_tiers' => [],
                'mlm_overrides' => [],
            ],
        ]);

        expect($template)->toBeInstanceOf(AffiliateCommissionTemplate::class)
            ->and($template->name)->toBe('Standard Commission')
            ->and($template->is_active)->toBeTrue();
    });

    it('auto-generates slug from name on creation', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'Premium Partner Rate',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        expect($template->slug)->toBe('premium-partner-rate');
    });

    it('does not overwrite explicit slug', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'My Template',
            'slug' => 'my-custom-slug',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        expect($template->slug)->toBe('my-custom-slug');
    });

    it('creates standard percentage template', function (): void {
        $template = AffiliateCommissionTemplate::query()->findOrFail(app(CommissionTemplateAdministration::class)->createStandardPercentage(
            'Standard 10%',
            1000,
            true
        ));

        expect($template->name)->toBe('Standard 10%')
            ->and($template->is_default)->toBeTrue()
            ->and($template->is_active)->toBeTrue()
            ->and($template->rules['commission_rules'][0]['rate'])->toBe(1000)
            ->and($template->rules['commission_rules'][0]['commission_type'])->toBe(CommissionType::Percentage->value);
    });

    it('creates tiered volume template with default tiers', function (): void {
        $template = AffiliateCommissionTemplate::query()->findOrFail(app(CommissionTemplateAdministration::class)->createTieredVolume(
            'Volume Based',
            500
        ));

        expect($template->name)->toBe('Volume Based')
            ->and($template->rules['commission_rules'][0]['rate'])->toBe(500)
            ->and($template->rules['volume_tiers'])->toHaveCount(4);
    });

    it('creates tiered volume template with custom tiers', function (): void {
        $customTiers = [
            ['min_volume' => 0, 'max_volume' => 50000, 'bonus_rate' => 0],
            ['min_volume' => 50001, 'max_volume' => null, 'bonus_rate' => 500],
        ];

        $template = AffiliateCommissionTemplate::query()->findOrFail(app(CommissionTemplateAdministration::class)->createTieredVolume(
            'Custom Volume',
            750,
            $customTiers
        ));

        $sortKeys = static function (array $tier): array {
            ksort($tier);

            return $tier;
        };

        expect(array_map($sortKeys, $template->rules['volume_tiers']))->toBe(array_map($sortKeys, $customTiers));
    });

    it('creates MLM template with override percentages', function (): void {
        $template = AffiliateCommissionTemplate::query()->findOrFail(app(CommissionTemplateAdministration::class)->createMlm(
            'MLM 3 Levels',
            1000,
            [50, 25, 10]
        ));

        expect($template->name)->toBe('MLM 3 Levels')
            ->and($template->rules['mlm_overrides'])->toBe([1 => 50, 2 => 25, 3 => 10]);
    });

    it('getDefault returns default active template', function (): void {
        AffiliateCommissionTemplate::create([
            'name' => 'Not Default',
            'slug' => 'not-default',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        AffiliateCommissionTemplate::create([
            'name' => 'Default Template',
            'slug' => 'default-template',
            'is_default' => true,
            'is_active' => true,
            'rules' => [],
        ]);

        $default = AffiliateCommissionTemplate::getDefault();

        expect($default)->not->toBeNull()
            ->and($default->name)->toBe('Default Template');
    });

    it('getDefault returns null when no default template', function (): void {
        AffiliateCommissionTemplate::create([
            'name' => 'Active but not default',
            'slug' => 'not-default',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        $default = AffiliateCommissionTemplate::getDefault();

        expect($default)->toBeNull();
    });

    it('scope active filters correctly', function (): void {
        AffiliateCommissionTemplate::create([
            'name' => 'Active Template',
            'slug' => 'active',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        AffiliateCommissionTemplate::create([
            'name' => 'Inactive Template',
            'slug' => 'inactive',
            'is_default' => false,
            'is_active' => false,
            'rules' => [],
        ]);

        $activeTemplates = AffiliateCommissionTemplate::active()->get();

        expect($activeTemplates)->toHaveCount(1)
            ->and($activeTemplates->first()->name)->toBe('Active Template');
    });

    it('scope default filters correctly', function (): void {
        AffiliateCommissionTemplate::create([
            'name' => 'Not Default',
            'slug' => 'not-default',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        AffiliateCommissionTemplate::create([
            'name' => 'Default Template',
            'slug' => 'default',
            'is_default' => true,
            'is_active' => true,
            'rules' => [],
        ]);

        $defaultTemplates = AffiliateCommissionTemplate::default()->get();

        expect($defaultTemplates)->toHaveCount(1)
            ->and($defaultTemplates->first()->name)->toBe('Default Template');
    });

    it('getCommissionRules returns rules array', function (): void {
        $rules = [
            [
                'type' => CommissionRuleType::Affiliate->value,
                'commission_type' => CommissionType::Percentage->value,
                'rate' => 1000,
                'conditions' => [],
            ],
        ];

        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => ['commission_rules' => $rules],
        ]);

        expect($template->getCommissionRules())->toBe($rules);
    });

    it('getCommissionRules returns empty array when no rules', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
        ]);

        expect($template->getCommissionRules())->toBe([]);
    });

    it('getVolumeTiers returns volume tiers array', function (): void {
        $tiers = [
            ['min_volume' => 0, 'max_volume' => 100000, 'bonus_rate' => 0],
            ['min_volume' => 100001, 'max_volume' => null, 'bonus_rate' => 100],
        ];

        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => ['volume_tiers' => $tiers],
        ]);

        expect($template->getVolumeTiers())->toBe($tiers);
    });

    it('getMlmOverrides returns mlm overrides array', function (): void {
        $overrides = [1 => 50, 2 => 25, 3 => 10];

        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => ['mlm_overrides' => $overrides],
        ]);

        expect($template->getMlmOverrides())->toBe($overrides);
    });

    it('applyToAffiliate updates affiliate commission fields', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => [
                'commission_rules' => [
                    [
                        'type' => CommissionRuleType::Affiliate->value,
                        'commission_type' => CommissionType::Percentage->value,
                        'rate' => 1500,
                        'conditions' => [],
                    ],
                ],
                'volume_tiers' => [],
            ],
        ]);

        $affiliate = Affiliate::create([
            'code' => 'TEST-001',
            'name' => 'Test Affiliate',
            'status' => Active::class,
            'commission_type' => 'percentage',
            'commission_rate' => 1000,
            'currency' => 'USD',
        ]);

        app(CommissionTemplateAdministration::class)->applyToAffiliate((string) $template->getKey(), (string) $affiliate->getKey());

        $affiliate->refresh();

        expect($affiliate->commission_type)->toBeInstanceOf(CommissionType::class)
            ->and($affiliate->commission_type)->toBe(CommissionType::Percentage)
            ->and($affiliate->commission_rate)->toBe(1500);
    });

    it('unsets other defaults when setting new default', function (): void {
        $template1 = AffiliateCommissionTemplate::query()->findOrFail(app(CommissionTemplateAdministration::class)->create([
            'name' => 'First Default',
            'slug' => 'first-default',
            'is_default' => true,
            'is_active' => true,
            'rules' => [],
        ]));

        $template2 = AffiliateCommissionTemplate::query()->findOrFail(app(CommissionTemplateAdministration::class)->create([
            'name' => 'Second Default',
            'slug' => 'second-default',
            'is_default' => true,
            'is_active' => true,
            'rules' => [],
        ]));

        $template1->refresh();

        expect($template1->is_default)->toBeFalse()
            ->and($template2->is_default)->toBeTrue();
    });

    it('casts is_default as boolean', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => '1',
            'is_active' => true,
            'rules' => [],
        ]);

        expect($template->is_default)->toBeBool()->toBeTrue();
    });

    it('casts is_active as boolean', function (): void {
        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => '0',
            'rules' => [],
        ]);

        expect($template->is_active)->toBeBool()->toBeFalse();
    });

    it('casts rules as array', function (): void {
        $rules = ['commission_rules' => [], 'volume_tiers' => []];

        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => $rules,
        ]);

        expect($template->rules)->toBeArray()
            ->and($template->rules)->toBe($rules);
    });

    it('casts metadata as array', function (): void {
        $metadata = ['category' => 'premium'];

        $template = AffiliateCommissionTemplate::create([
            'name' => 'Test',
            'slug' => 'test',
            'is_default' => false,
            'is_active' => true,
            'rules' => [],
            'metadata' => $metadata,
        ]);

        expect($template->metadata)->toBeArray()
            ->and($template->metadata)->toBe($metadata);
    });

    it('uses correct table name from config', function (): void {
        $template = new AffiliateCommissionTemplate;

        expect($template->getTable())->toBe('affiliate_commission_templates');
    });

});

it('selects active templates through the owning feature and deletes through its administration API', function (): void {
    $administration = app(CommissionTemplateAdministration::class);
    $id = $administration->createStandardPercentage('Selectable Premium', 1250);
    $inactiveId = $administration->create([
        'name' => 'Selectable Inactive',
        'is_active' => false,
        'rules' => [],
    ]);

    $reader = app(CommissionTemplateReader::class);

    expect($reader->search('Selectable'))->toBe([$id => 'Selectable Premium'])
        ->and($reader->find($inactiveId))->toBeNull()
        ->and($reader->find($id)?->commissionType)->toBe('percentage')
        ->and($reader->find($id)?->rate)->toBe(1250);

    expect($administration->delete($id))->toBeTrue()
        ->and($reader->find($id))->toBeNull();
});
