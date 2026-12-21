<?php

declare(strict_types=1);
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\PendingConversion;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\FilamentAffiliates\Features\Conversions\EntryPoints\Filament\Relations\ConversionsRelationManager;
use AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource\Schemas\AffiliateForm;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

it('conversion resource schemas use neutral reference fields', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);

    $infolistSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Conversions/EntryPoints/Filament/Resources/AffiliateConversionResource/Schemas/AffiliateConversionInfolist.php');
    $tableSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Conversions/EntryPoints/Filament/Resources/AffiliateConversionResource/Tables/AffiliateConversionsTable.php');

    expect($infolistSource)
        ->toContain("TextEntry::make('external_reference')")
        ->toContain("TextEntry::make('subject_key')")
        ->toContain("Section::make('Source reference')")
        ->toContain("TextEntry::make('source_scope')")
        ->toContain("TextEntry::make('payer_reference')")
        ->toContain("TextEntry::make('accepted_external_leg_id')")
        ->not->toContain("Section::make('Cart Integration')")
        ->and($tableSource)
        ->toContain("TextColumn::make('external_reference')")
        ->toContain("AffiliateGate::recordOrPermission('update', AffiliateConversion::class, \$record)")
        ->not->toContain("->label('Order / Ref')");
});

it('fraud review surfaces share canonical authorization semantics', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);

    $fraudResourceSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Fraud/EntryPoints/Filament/Resources/AffiliateFraudSignalResource.php');
    $fraudPageSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Fraud/EntryPoints/Filament/Pages/FraudReviewPage.php');
    $fraudWidgetSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Fraud/EntryPoints/Filament/Widgets/FraudAlertWidget.php');

    expect($fraudResourceSource)
        ->toContain("AffiliateGate::recordOrPermission('update', AffiliateFraudSignal::class, \$record)")
        ->and($fraudPageSource)
        ->toContain("AffiliateGate::recordOrPermission('update', AffiliateFraudSignal::class, \$record)")
        ->toContain("PermissionKey::forModel(Affiliate::class, 'approve')")
        ->and($fraudWidgetSource)
        ->toContain("AffiliateGate::recordOrPermission('update', AffiliateFraudSignal::class, \$record)");
});

it('affiliate portal views and schemas use state helpers instead of enum value properties', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);

    $dashboardSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/resources/views/pages/portal/dashboard.blade.php');
    $infolistSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Conversions/EntryPoints/Filament/Resources/AffiliateConversionResource/Schemas/AffiliateConversionInfolist.php');
    $tableSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Identity/EntryPoints/Filament/Resources/AffiliateResource/Tables/AffiliatesTable.php');

    expect($dashboardSource)
        ->toContain(':color="$affiliate->status->color()"')
        ->toContain('{{ $affiliate->status->label() }}')
        ->toContain(':color="$conversion->status->color()"')
        ->toContain('{{ $conversion->status->label() }}')
        ->not->toContain('status->value')
        ->and($infolistSource)
        ->toContain('ConversionStatus::fromString($state)->color()')
        ->toContain('ConversionStatus::fromString($state)->label()')
        ->not->toContain('$state?->value ?? $state')
        ->and($tableSource)
        ->toContain('AffiliateStatus::colorFor($state)');
});

it('affiliate portal ships package-owned styling hooks instead of relying on app themes', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);

    $dashboardSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/resources/views/pages/portal/dashboard.blade.php');
    $linksSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/resources/views/pages/portal/links.blade.php');
    $conversionsSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/resources/views/pages/portal/conversions.blade.php');
    $payoutsSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/resources/views/pages/portal/payouts.blade.php');
    $stylesheetSource = file_get_contents($repositoryRoot . '/packages/filament-affiliates/resources/css/affiliate-portal.css');

    expect($dashboardSource)
        ->toContain('fia-portal-hero')
        ->toContain('fia-portal-stats')
        ->toContain('fia-portal-status')
        ->not->toContain('bg-gradient-to-r')
        ->not->toContain('!p-4')
        ->and($linksSource)
        ->toContain('fia-portal-inline-code')
        ->and($conversionsSource)
        ->toContain('fia-portal-summary-grid')
        ->and($payoutsSource)
        ->toContain('fia-portal-summary-grid')
        ->and($stylesheetSource)
        ->toContain('.fia-portal-hero')
        ->toContain('.fia-portal-status .fi-badge')
        ->toContain('.fia-portal-stats');
});

it('AffiliatePayoutsTable uses canonical payout status values', function (): void {
    $repositoryRoot = dirname(__DIR__, 4);
    $source = file_get_contents($repositoryRoot . '/packages/filament-affiliates/src/Features/Payouts/EntryPoints/Filament/Resources/AffiliatePayoutResource/Tables/AffiliatePayoutsTable.php');

    expect($source)
        ->toContain('PayoutStatus::options()')
        ->toContain('CompletedPayout::value()')
        ->toContain('ProcessingPayout::value()')
        ->toContain('FailedPayout::value()')
        ->not->toContain("updateStatus(\$payout, 'paid')")
        ->not->toContain("updateStatus(\$payout, 'queued')");
});

class AffiliateFormSchemaHostComponent extends Component implements HasSchemas, HasTable
{
    use InteractsWithSchemas;
    use InteractsWithTable;

    public ?array $data = [];

    public function render()
    {
        return view('livewire.placeholder');
    }
}

it('affiliate form keeps computed network depth read-only', function (): void {
    $schema = AffiliateForm::configure(
        Schema::make(new AffiliateFormSchemaHostComponent)->statePath('data')
    );

    $field = $schema->getComponent('network_depth');

    expect($field)->not->toBeNull()
        ->and($field->isDisabled())->toBeTrue()
        ->and($field->isDehydrated())->toBeFalse();
});

it('conversion relation actions are hidden on adjustment rows', function (): void {
    $admin = User::factory()->create();
    $this->actingAs($admin);
    Gate::before(static fn (): bool => true);
    $host = new AffiliateFormSchemaHostComponent;
    $table = (new ConversionsRelationManager)->table(Table::make($host));

    foreach (['approve' => PendingConversion::class, 'reject' => PendingConversion::class, 'mark_paid' => ApprovedConversion::class] as $name => $status) {
        $action = $table->getAction($name);
        $root = new AffiliateConversion(['status' => $status, 'conversion_type' => 'external']);
        $child = new AffiliateConversion(['status' => $status, 'conversion_type' => 'adjustment', 'parent_conversion_id' => 'root-id']);

        $action->livewire($host)->record($root);
        expect($action->isVisible())->toBeTrue();
        $action->record($child);
        expect($action->isVisible())->toBeFalse();
    }
});
