<?php

declare(strict_types=1);

use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Pages\ConversionEvidenceReviewPage;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateCustomerAssignmentResource;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateLinkResource;
use AIArmada\FilamentAffiliates\Features\Attribution\EntryPoints\Filament\Resources\AffiliateTouchpointResource;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Pages\ManageAffiliateBonusSettings;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Pages\ManageAffiliateCommissionSettings;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Pages\PerformanceBonusesPage;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Resources\AffiliateCommissionTemplateResource;
use AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Resources\AffiliateVolumeTierResource;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Resources\AffiliateSupportTicketResource;
use AIArmada\FilamentAffiliates\Features\Compliance\EntryPoints\Filament\Resources\AffiliateTaxDocumentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateBudgetCommitmentResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateConversionResource;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Resources\AffiliateReconciliationDiscrepancyResource;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Pages\FraudReviewPage;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Resources\AffiliateFraudSignalResource;
use AIArmada\FilamentAffiliates\Features\Fraud\EntryPoints\Filament\Widgets\FraudAlertWidget;
use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Pages\ManageAffiliatePayoutSettings;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Pages\PayoutBatchPage;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Resources\AffiliatePayoutResource;
use AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Widgets\PayoutQueueWidget;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateCreativeResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramResource;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Pages\ReportsPage;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Widgets\AffiliateStatsWidget;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Widgets\PerformanceOverviewWidget;
use AIArmada\FilamentAffiliates\Features\Reporting\EntryPoints\Filament\Widgets\RealTimeActivityWidget;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateRankHistoryResource;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateRankResource;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Resources\AffiliateUplineResource;
use AIArmada\FilamentAffiliates\Features\Upline\EntryPoints\Filament\Widgets\UplineVisualizationWidget;
use AIArmada\FilamentAffiliates\FilamentAffiliates;
use AIArmada\FilamentAffiliates\FilamentAffiliatesPlugin;
use Filament\Panel;

it('resolves the plugin through its factory and public entry points', function (): void {
    $plugin = FilamentAffiliatesPlugin::make();

    expect($plugin)
        ->toBeInstanceOf(FilamentAffiliatesPlugin::class)
        ->and($plugin->getId())->toBe('filament-affiliates')
        ->and(FilamentAffiliates::make())->toBeInstanceOf(FilamentAffiliatesPlugin::class)
        ->and(FilamentAffiliates::get())->toBeInstanceOf(FilamentAffiliatesPlugin::class);
});

it('registers affiliate resources, pages, and widgets', function (): void {
    $panel = Panel::make();

    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))->toEqualCanonicalizing([
        AffiliateResource::class,
        AffiliateConversionResource::class,
        AffiliatePayoutResource::class,
        AffiliateProgramResource::class,
        AffiliateCommissionTemplateResource::class,
        AffiliateVolumeTierResource::class,
        AffiliateLinkResource::class,
        AffiliateTouchpointResource::class,
        AffiliateRankResource::class,
        AffiliateRankHistoryResource::class,
        AffiliateSupportTicketResource::class,
        AffiliateTaxDocumentResource::class,
        AffiliateUplineResource::class,
        AffiliateFraudSignalResource::class,
        AffiliateCreativeResource::class,
        AffiliateProgramPolicyVersionResource::class,
        AffiliateCustomerAssignmentResource::class,
        AffiliateReconciliationDiscrepancyResource::class,
        AffiliateBudgetCommitmentResource::class,
    ]);
    expect(array_values($panel->getPages()))->toEqualCanonicalizing([
        ConversionEvidenceReviewPage::class,
        ManageAffiliateCommissionSettings::class,
        FraudReviewPage::class,
        PayoutBatchPage::class,
        ManageAffiliatePayoutSettings::class,
        PerformanceBonusesPage::class,
        ManageAffiliateBonusSettings::class,
        ReportsPage::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        AffiliateStatsWidget::class,
        PerformanceOverviewWidget::class,
        RealTimeActivityWidget::class,
        FraudAlertWidget::class,
        PayoutQueueWidget::class,
        UplineVisualizationWidget::class,
    ]);
});

it('skips payout and program admin surfaces when commission tracking is disabled', function (): void {
    config()->set('affiliates.features.commission_tracking.enabled', false);

    $panel = Panel::make();

    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))->toEqualCanonicalizing([
        AffiliateResource::class,
        AffiliateConversionResource::class,
        AffiliateLinkResource::class,
        AffiliateTouchpointResource::class,
        AffiliateRankResource::class,
        AffiliateRankHistoryResource::class,
        AffiliateSupportTicketResource::class,
        AffiliateTaxDocumentResource::class,
        AffiliateUplineResource::class,
        AffiliateFraudSignalResource::class,
        AffiliateCreativeResource::class,
        AffiliateCustomerAssignmentResource::class,
    ]);
    expect(array_values($panel->getPages()))->toEqualCanonicalizing([
        ConversionEvidenceReviewPage::class,
        ManageAffiliateCommissionSettings::class,
        FraudReviewPage::class,
        ReportsPage::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        AffiliateStatsWidget::class,
        PerformanceOverviewWidget::class,
        RealTimeActivityWidget::class,
        FraudAlertWidget::class,
        UplineVisualizationWidget::class,
    ]);
});

it('skips link admin surface when links feature is disabled', function (): void {
    config()->set('filament-affiliates.features.admin.links', false);

    $panel = Panel::make();

    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))->toEqualCanonicalizing([
        AffiliateResource::class,
        AffiliateConversionResource::class,
        AffiliatePayoutResource::class,
        AffiliateProgramResource::class,
        AffiliateCommissionTemplateResource::class,
        AffiliateVolumeTierResource::class,
        AffiliateTouchpointResource::class,
        AffiliateRankResource::class,
        AffiliateRankHistoryResource::class,
        AffiliateSupportTicketResource::class,
        AffiliateTaxDocumentResource::class,
        AffiliateUplineResource::class,
        AffiliateFraudSignalResource::class,
        AffiliateCreativeResource::class,
        AffiliateProgramPolicyVersionResource::class,
        AffiliateCustomerAssignmentResource::class,
        AffiliateReconciliationDiscrepancyResource::class,
        AffiliateBudgetCommitmentResource::class,
    ]);
    expect(array_values($panel->getPages()))->toEqualCanonicalizing([
        ConversionEvidenceReviewPage::class,
        ManageAffiliateCommissionSettings::class,
        FraudReviewPage::class,
        PayoutBatchPage::class,
        ManageAffiliatePayoutSettings::class,
        PerformanceBonusesPage::class,
        ManageAffiliateBonusSettings::class,
        ReportsPage::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        AffiliateStatsWidget::class,
        PerformanceOverviewWidget::class,
        RealTimeActivityWidget::class,
        FraudAlertWidget::class,
        PayoutQueueWidget::class,
        UplineVisualizationWidget::class,
    ]);
});

it('skips commission template admin surface when commission management is disabled', function (): void {
    config()->set('filament-affiliates.features.admin.commission_management', false);

    $panel = Panel::make();

    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))->toEqualCanonicalizing([
        AffiliateResource::class,
        AffiliateConversionResource::class,
        AffiliatePayoutResource::class,
        AffiliateProgramResource::class,
        AffiliateVolumeTierResource::class,
        AffiliateLinkResource::class,
        AffiliateTouchpointResource::class,
        AffiliateRankResource::class,
        AffiliateRankHistoryResource::class,
        AffiliateSupportTicketResource::class,
        AffiliateTaxDocumentResource::class,
        AffiliateUplineResource::class,
        AffiliateFraudSignalResource::class,
        AffiliateCreativeResource::class,
        AffiliateProgramPolicyVersionResource::class,
        AffiliateCustomerAssignmentResource::class,
        AffiliateReconciliationDiscrepancyResource::class,
        AffiliateBudgetCommitmentResource::class,
    ]);
    expect(array_values($panel->getPages()))->toEqualCanonicalizing([
        ConversionEvidenceReviewPage::class,
        ManageAffiliateCommissionSettings::class,
        FraudReviewPage::class,
        PayoutBatchPage::class,
        ManageAffiliatePayoutSettings::class,
        PerformanceBonusesPage::class,
        ReportsPage::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        AffiliateStatsWidget::class,
        PerformanceOverviewWidget::class,
        RealTimeActivityWidget::class,
        FraudAlertWidget::class,
        PayoutQueueWidget::class,
        UplineVisualizationWidget::class,
    ]);
});

it('hides volume tiers when the volume tier feature is disabled', function (): void {
    config()->set('filament-affiliates.features.admin.volume_tiers', false);

    $method = new ReflectionMethod(FilamentAffiliatesPlugin::class, 'getResources');
    $resources = $method->invoke(new FilamentAffiliatesPlugin);

    expect($resources)
        ->toContain(AffiliateCommissionTemplateResource::class)
        ->not->toContain(AffiliateVolumeTierResource::class);
});

it('skips support and compliance admin surfaces when support compliance is disabled', function (): void {
    config()->set('affiliates.features.commission_tracking.enabled', true);
    config()->set('filament-affiliates.features.admin', [
        'conversions' => true,
        'payouts' => true,
        'programs' => true,
        'commission_management' => true,
        'volume_tiers' => true,
        'links' => true,
        'attribution' => true,
        'ranks' => true,
        'support_compliance' => false,
        'fraud_monitoring' => true,
        'reports' => true,
        'upline_visualization' => true,
        'creatives' => true,
    ]);

    $panel = Panel::make();

    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))->toEqualCanonicalizing([
        AffiliateResource::class,
        AffiliateConversionResource::class,
        AffiliatePayoutResource::class,
        AffiliateProgramResource::class,
        AffiliateCommissionTemplateResource::class,
        AffiliateVolumeTierResource::class,
        AffiliateLinkResource::class,
        AffiliateTouchpointResource::class,
        AffiliateRankResource::class,
        AffiliateRankHistoryResource::class,
        AffiliateUplineResource::class,
        AffiliateFraudSignalResource::class,
        AffiliateCreativeResource::class,
        AffiliateProgramPolicyVersionResource::class,
        AffiliateCustomerAssignmentResource::class,
        AffiliateReconciliationDiscrepancyResource::class,
        AffiliateBudgetCommitmentResource::class,
    ]);
    expect(array_values($panel->getPages()))->toEqualCanonicalizing([
        ConversionEvidenceReviewPage::class,
        ManageAffiliateCommissionSettings::class,
        FraudReviewPage::class,
        PayoutBatchPage::class,
        ManageAffiliatePayoutSettings::class,
        PerformanceBonusesPage::class,
        ManageAffiliateBonusSettings::class,
        ReportsPage::class,
    ]);
    expect(array_values($panel->getWidgets()))->toEqualCanonicalizing([
        AffiliateStatsWidget::class,
        PerformanceOverviewWidget::class,
        RealTimeActivityWidget::class,
        FraudAlertWidget::class,
        PayoutQueueWidget::class,
        UplineVisualizationWidget::class,
    ]);
});

it('omits commercial integrity resources when their admin features are disabled', function (): void {
    config()->set('filament-affiliates.features.admin.policy_versions', false);
    config()->set('filament-affiliates.features.admin.customer_assignments', false);
    config()->set('filament-affiliates.features.admin.reconciliation', false);
    config()->set('filament-affiliates.features.admin.budget_commitments', false);

    $panel = Panel::make();
    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))
        ->not->toContain(AffiliateProgramPolicyVersionResource::class)
        ->not->toContain(AffiliateCustomerAssignmentResource::class)
        ->not->toContain(AffiliateReconciliationDiscrepancyResource::class)
        ->not->toContain(AffiliateBudgetCommitmentResource::class)
        ->toContain(AffiliateConversionResource::class)
        ->toContain(AffiliateProgramResource::class)
        ->toContain(AffiliateLinkResource::class);
});

it('gates commission integrity resources behind commission tracking but not customer assignments', function (): void {
    config()->set('affiliates.features.commission_tracking.enabled', false);

    $panel = Panel::make();
    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getResources()))
        ->not->toContain(AffiliateProgramPolicyVersionResource::class)
        ->not->toContain(AffiliateReconciliationDiscrepancyResource::class)
        ->not->toContain(AffiliateBudgetCommitmentResource::class)
        ->toContain(AffiliateCustomerAssignmentResource::class);
});

it('omits the evidence review page when attribution is disabled', function (): void {
    config()->set('filament-affiliates.features.admin.attribution', false);

    $panel = Panel::make();
    (new FilamentAffiliatesPlugin)->register($panel);

    expect(array_values($panel->getPages()))->not->toContain(ConversionEvidenceReviewPage::class);
});
