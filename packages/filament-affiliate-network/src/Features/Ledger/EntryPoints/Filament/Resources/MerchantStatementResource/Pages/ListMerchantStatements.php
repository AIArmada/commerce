<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliateNetwork\Features\Ledger\EntryPoints\Filament\Resources\MerchantStatementResource\Pages;

use AIArmada\AffiliateNetwork\Features\Ledger\Actions\GenerateMerchantStatement;
use AIArmada\AffiliateNetwork\Platform\RelatedModelResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\FilamentAffiliateNetwork\Features\Ledger\EntryPoints\Filament\Resources\MerchantStatementResource;
use AIArmada\FilamentAffiliateNetwork\Platform\NetworkAdminAccess;
use Carbon\CarbonImmutable;
use Filament\Actions;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use InvalidArgumentException;

final class ListMerchantStatements extends ListRecords
{
    protected static string $resource = MerchantStatementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('generate')
                ->authorize(fn (): bool => NetworkAdminAccess::allows())
                ->label('Generate')
                ->icon('heroicon-o-plus-circle')
                ->color('primary')
                ->form([
                    Select::make('site_id')
                        ->label('Site')
                        ->options(fn (): array => OwnerScopeOverride::withoutIncludeGlobal(fn (): array => RelatedModelResolver::resolve('site')::query()
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all()))
                        ->searchable()
                        ->required(),
                    TextInput::make('currency')
                        ->label('Currency')
                        ->length(3)
                        ->alpha()
                        ->required(),
                    DatePicker::make('period_start')
                        ->label('Period start')
                        ->required(),
                    DatePicker::make('period_end')
                        ->label('Period end')
                        ->required()
                        ->afterOrEqual('period_start'),
                ])
                ->action(function (array $data): void {
                    $site = OwnerScopeOverride::withoutIncludeGlobal(fn () => RelatedModelResolver::resolve('site')::query()
                        ->whereKey((string) $data['site_id'])
                        ->firstOrFail());

                    $config = OwnerScopeConfigFactory::forModelClass(RelatedModelResolver::resolve('merchant_statement'));
                    $owner = OwnerContext::resolveConfigured($config);

                    if ($config->enabled) {
                        OwnerContext::assertResolvedOrExplicitGlobal($owner);
                    }

                    try {
                        $statement = OwnerContext::withOwner($owner, fn () => app(GenerateMerchantStatement::class)->execute(
                            (string) $site->getKey(),
                            (string) $data['currency'],
                            CarbonImmutable::parse((string) $data['period_start'])->startOfDay(),
                            CarbonImmutable::parse((string) $data['period_end'])->endOfDay(),
                        ));
                    } catch (InvalidArgumentException $exception) {
                        Notification::make()
                            ->title('Statement not generated')
                            ->body($exception->getMessage())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Statement generated')
                        ->body((string) $statement->statement_number)
                        ->success()
                        ->send();
                }),
        ];
    }
}
