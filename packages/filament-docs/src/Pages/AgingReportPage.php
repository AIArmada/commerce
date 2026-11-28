<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Pages;

use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\FilamentDocs\Queries\AgingReport;
use AIArmada\FilamentDocs\Resources\DocResource;
use AIArmada\FilamentDocs\Support\DocPermissions;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

final class AgingReportPage extends Page implements HasTable
{
    use InteractsWithTable;

    /** @var array<string, array<string, array{count: int, amount_minor: int}>> */
    private array $agingSummaries = [];

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $navigationLabel = 'Aging Report';

    /** @var view-string */
    protected string $view = 'filament-docs::pages.aging-report';

    public static function canAccess(): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT, 'viewAny');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function getTitle(): string
    {
        return 'Accounts Receivable Aging Report (' . AgingReport::currency() . ')';
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                AgingReport::query()
            )
            ->columns([
                TextColumn::make('doc_number')
                    ->label('Document #')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('doc_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state))),

                TextColumn::make('customer_data.name')
                    ->label('Customer')
                    ->searchable()
                    ->default('-'),

                TextColumn::make('issue_date')
                    ->label('Issue Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('due_date')
                    ->label('Due Date')
                    ->date()
                    ->sortable(),

                TextColumn::make('days_overdue')
                    ->label('Days Overdue')
                    ->getStateUsing(fn (Doc $record): int => AgingReport::daysOverdue($record, CarbonImmutable::today()))
                    ->badge()
                    ->color(function (int $state): string {
                        if ($state === 0) {
                            return 'success';
                        }
                        if ($state <= 30) {
                            return 'warning';
                        }
                        if ($state <= 60) {
                            return 'orange';
                        }

                        return 'danger';
                    }),

                TextColumn::make('aging_bucket')
                    ->label('Aging')
                    ->getStateUsing(fn (Doc $record): string => match (AgingReport::bucket(AgingReport::daysOverdue($record, CarbonImmutable::today()))) {
                        'current' => 'Current',
                        '90+' => '91+ Days',
                        default => AgingReport::bucket(AgingReport::daysOverdue($record, CarbonImmutable::today())) . ' Days',
                    })
                    ->badge(),

                TextColumn::make('outstanding_minor')
                    ->label('Outstanding')
                    ->getStateUsing(fn (Doc $record): int => AgingReport::outstanding($record))
                    ->formatStateUsing(fn (int $state, Doc $record): string => MoneyFormatter::formatMinor($state, $record->currency)),

                TextColumn::make('status')
                    ->badge()
                    ->color(fn (DocStatus $state): string => $state->color()),
            ])
            ->filters([
                SelectFilter::make('aging_bucket')
                    ->label('Aging')
                    ->options([
                        'current' => 'Current',
                        '1-30' => '1-30 Days',
                        '31-60' => '31-60 Days',
                        '61-90' => '61-90 Days',
                        '90+' => '91+ Days',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => AgingReport::filterBucket($query, $data['value'] ?? '', CarbonImmutable::today())),

                SelectFilter::make('status')
                    ->options(DocStatus::options()),
            ])
            ->defaultSort('due_date', 'asc')
            ->recordActions([
                Action::make('view')
                    ->url(fn (Doc $record): string => DocResource::getUrl('view', ['record' => $record]))
                    ->icon('heroicon-o-eye'),
            ]);
    }

    /**
     * Get aging summary data for the header cards.
     *
     * @return array<string, array{count: int, amount_minor: int}>
     */
    public function getAgingSummary(): array
    {
        $key = OwnerScopeKey::forOwner(OwnerContext::resolve()) . ':' . AgingReport::currency() . ':' . CarbonImmutable::today()->toDateString();

        return $this->agingSummaries[$key] ??= app(AgingReport::class)->summary();
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-docs.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-docs.resources.navigation_sort.aging_report', 100);
    }
}
