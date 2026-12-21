<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Commissions\EntryPoints\Filament\Pages;

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Exceptions\FinancialValuationUnavailable;
use AIArmada\Affiliates\Features\Commissions\Api\PerformanceBonusCalculation;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusPosting;
use AIArmada\Affiliates\Features\Conversions\Api\PerformanceBonusQueries;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Support\BonusMonth;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\CommerceSupport\Support\MoneyNormalizer;
use BackedEnum;
use Brick\Math\Exception\IntegerOverflowException;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Throwable;
use UnitEnum;

final class PerformanceBonusesPage extends Page implements HasForms, HasTable
{
    use InteractsWithForms;
    use InteractsWithTable;

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * Preview rows keyed by bonus type: count plus minor-unit totals by currency.
     *
     * @var array<string, array{count: int, totals: array<string, int>}>
     */
    public array $preview = [];

    public ?string $previewMonth = null;

    /** @var array<string, string> */
    public array $deferred = [];

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-trophy';

    protected static ?string $navigationLabel = 'Performance Bonuses';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-affiliates.pages.navigation_sort.performance_bonuses');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function canAccess(): bool
    {
        return FilamentGate::allows('payout', Affiliate::class);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function getTitle(): string
    {
        return __('Performance Bonuses');
    }

    /** @var view-string */
    protected string $view = 'filament-affiliates::pages.performance-bonuses';

    public function mount(): void
    {
        $this->data = ['month' => CarbonImmutable::now()->startOfMonth()->subMonth()->format('Y-m')];

        $this->getSchema('form')?->fill($this->data);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\TextInput::make('month')
                    ->label(__('Month'))
                    ->helperText(__('YYYY-MM. Open months are provisional; only closed months can be awarded.'))
                    ->required()
                    ->regex('/^\d{4}-(0[1-9]|1[0-2])$/')
                    ->default(CarbonImmutable::now()->startOfMonth()->subMonth()->format('Y-m')),
            ])
            ->statePath('data');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('Preview')
                ->icon('heroicon-o-eye')
                ->color('gray')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);

                    $this->refreshPreview();
                }),

            Action::make('award')
                ->label('Award calculated bonuses')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Credits a complete closed-month batch in the current owner scope. Accepted rankings are immutable.')
                ->action(function (): void {
                    abort_unless(static::canAccess(), 403);

                    $this->clearPreview();
                    $range = $this->monthRange();

                    if ($range === null) {
                        $this->invalidMonthNotification();

                        return;
                    }

                    [$from, $to] = $range;

                    if (! BonusMonth::isClosed($to)) {
                        Notification::make()
                            ->title('Open bonus period')
                            ->body('Only closed months can be awarded. Preview the current month without posting.')
                            ->warning()
                            ->send();

                        return;
                    }

                    $result = $this->processTypes($from, $to, true);

                    if ($result['deferred'] !== []) {
                        $this->deferredNotification($result['deferred'], $result['awarded']);

                        return;
                    }

                    Notification::make()
                        ->title('Bonuses awarded')
                        ->body("Newly awarded: {$result['awarded']}")
                        ->success()
                        ->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                AffiliateConversion::query()
                    ->forOwner()
                    ->whereNotNull('performance_bonus_key')
                    ->latest('occurred_at')
            )
            ->columns([
                Tables\Columns\TextColumn::make('affiliate_code')
                    ->label('Affiliate')
                    ->searchable()
                    ->sortable(),

                Tables\Columns\TextColumn::make('metadata.bonus_type')
                    ->label('Bonus')
                    ->badge()
                    ->formatStateUsing(fn ($state): string => CommissionRuleType::tryFrom((string) $state)?->label() ?? (string) $state),

                Tables\Columns\TextColumn::make('commission_minor')
                    ->label('Amount')
                    ->formatStateUsing(fn ($state, $record): string => MoneyFormatter::formatMinor((int) $state, $record->commission_currency ?? 'MYR'))
                    ->sortable(),

                Tables\Columns\TextColumn::make('metadata.metrics.period')
                    ->label('Period'),

                Tables\Columns\TextColumn::make('occurred_at')
                    ->label('Awarded')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('bonus_type')
                    ->label('Bonus')
                    ->options(fn (): array => app(PerformanceBonusQueries::class)->awardedTypes())
                    ->query(function ($query, array $data): void {
                        $value = $data['value'] ?? null;

                        if (is_string($value) && $value !== '') {
                            $query->where('metadata->bonus_type', $value);
                        }
                    }),
            ]);
    }

    private function clearPreview(): void
    {
        $this->preview = [];
        $this->previewMonth = null;
        $this->deferred = [];
    }

    private function refreshPreview(): void
    {
        $this->clearPreview();
        $range = $this->monthRange();

        if ($range === null) {
            $this->invalidMonthNotification();

            return;
        }

        [$from, $to] = $range;
        $result = $this->processTypes($from, $to, false);

        if ($result['deferred'] !== []) {
            $this->deferredNotification($result['deferred']);
        }
    }

    /** @return array{awarded: int, deferred: array<string, string>} */
    private function processTypes(CarbonImmutable $from, CarbonImmutable $to, bool $award): array
    {
        $engine = app(PerformanceBonusCalculation::class);
        $preview = [];
        $deferred = [];
        $awarded = 0;

        foreach (CommissionRuleType::performanceBonusCases() as $type) {
            $postingAttempted = false;

            try {
                $bonuses = $engine->calculatePerformanceBonuses($type->value, $from, $to);

                if ($bonuses === []) {
                    continue;
                }

                $totals = [];

                foreach ($bonuses as $bonus) {
                    $currency = $bonus['currency'];
                    $totals[$currency] = MoneyNormalizer::addMinor($totals[$currency] ?? 0, $bonus['amount_minor']);
                }

                if ($award) {
                    $postingAttempted = true;
                    $awarded += app(PerformanceBonusPosting::class)->award($bonuses);
                }

                $preview[$type->value] = ['count' => count($bonuses), 'totals' => $totals];
            } catch (FinancialValuationUnavailable $exception) {
                $deferred[$type->value] = $exception->getMessage();
            } catch (IntegerOverflowException) {
                $deferred[$type->value] = 'Bonus totals exceed the supported integer range.';
            } catch (Throwable $exception) {
                report($exception);
                $deferred[$type->value] = $postingAttempted
                    ? 'Award could not be confirmed. Recheck the award ledger before retrying.'
                    : 'Calculation failed. Review the application logs.';
            }
        }

        $this->preview = $preview;
        $this->previewMonth = $from->format('Y-m');
        $this->deferred = $deferred;

        return ['awarded' => $awarded, 'deferred' => $deferred];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    private function monthRange(): ?array
    {
        /** @var array<string, mixed> $state */
        $state = $this->getSchema('form')?->getState() ?? $this->data ?? [];

        return BonusMonth::parse($state['month'] ?? null);
    }

    /** @param array<string, string> $deferred */
    private function deferredNotification(array $deferred, ?int $awarded = null): void
    {
        $messages = [];

        foreach ($deferred as $type => $reason) {
            $messages[] = "{$type}: {$reason}";
        }

        $body = implode('; ', $messages);

        Notification::make()
            ->title('Bonus types deferred')
            ->body($awarded === null ? $body : "Confirmed newly awarded: {$awarded}. {$body}")
            ->warning()
            ->send();
    }

    private function invalidMonthNotification(): void
    {
        Notification::make()
            ->title('Invalid month')
            ->body('Expected YYYY-MM, e.g. 2026-09.')
            ->danger()
            ->send();
    }
}
