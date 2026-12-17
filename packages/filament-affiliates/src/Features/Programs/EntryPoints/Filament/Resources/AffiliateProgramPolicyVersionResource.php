<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Programs\Api\ProgramPolicyAdministration;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource\Pages\ListAffiliateProgramPolicyVersions;
use AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramPolicyVersionResource\Pages\ViewAffiliateProgramPolicyVersion;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use UnitEnum;

final class AffiliateProgramPolicyVersionResource extends Resource
{
    protected static ?string $model = AffiliateProgramPolicyVersion::class;

    protected static bool $isScopedToTenant = false;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $panel = Filament::getCurrentPanel();

        if ($panel?->hasTenancy()) {
            $tenant = Filament::getTenant();
            $query->withoutGlobalScope('program_owner');

            if ($tenant === null || static::tenantContextMismatch($tenant)) {
                $query->whereRaw('1 = 0');
            } else {
                $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

                $query->whereIn('program_id', function (QueryBuilder $subQuery) use ($config, $tenant): void {
                    $subQuery->select('id')
                        ->from(config('affiliates.database.tables.programs', 'affiliate_programs'))
                        ->where($config->ownerTypeColumn, $tenant->getMorphClass())
                        ->where($config->ownerIdColumn, $tenant->getKey());
                });
            }
        }

        return $query;
    }

    public static function assertTenantProgramAccess(string $programId): void
    {
        $panel = Filament::getCurrentPanel();

        if ($panel === null || ! $panel->hasTenancy()) {
            return;
        }

        $tenant = Filament::getTenant();

        if ($tenant === null || static::tenantContextMismatch($tenant) || ! Str::isUuid($programId)
            || ! AffiliateProgram::query()->whereKey($programId)->whereMorphedTo('owner', $tenant)->exists()) {
            abort(403);
        }
    }

    private static function tenantContextMismatch(Model $tenant): bool
    {
        $config = OwnerScopeConfigFactory::fromConfig('affiliates.owner');

        if ($config->enabled) {
            $owner = OwnerContext::resolveConfigured($config);
        } elseif (OwnerContext::hasOverride()) {
            $owner = OwnerContext::resolve();
        } else {
            return false;
        }

        return $owner === null || $owner->getMorphClass() !== $tenant->getMorphClass() || (string) $owner->getKey() !== (string) $tenant->getKey();
    }

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $modelLabel = 'program policy version';

    protected static ?string $pluralModelLabel = 'program policy versions';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-affiliates.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-affiliates.resources.navigation_sort.affiliate_program_policy_versions', 64);
    }

    public static function canViewAny(): bool
    {
        return FilamentPermission::hasAbility('affiliate.viewAny');
    }

    public static function canView(Model $record): bool
    {
        return FilamentPermission::hasAbility('affiliate.view');
    }

    public static function canCreate(): bool
    {
        return FilamentPermission::hasAbility('affiliate.create');
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function table(Table $table): Table
    {
        $programLabels = [];

        return $table
            ->columns([
                Tables\Columns\TextColumn::make('program_id')
                    ->label('Program')
                    ->formatStateUsing(function ($state) use (&$programLabels): string {
                        $id = (string) $state;

                        return $programLabels[$id] ??= app(ProgramReferenceReader::class)->label($id) ?? $id;
                    }),
                Tables\Columns\TextColumn::make('version_number')->label('Version')->sortable(),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('commission_type')->label('Type'),
                Tables\Columns\TextColumn::make('commission_value')->label('Value'),
                Tables\Columns\TextColumn::make('effective_from')->label('Effective From')->dateTime(),
                Tables\Columns\TextColumn::make('effective_until')->label('Effective Until')->dateTime()->placeholder('—'),
                Tables\Columns\TextColumn::make('published_at')->label('Published')->dateTime()->placeholder('—'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options([
                    'draft' => 'Draft',
                    'active' => 'Active',
                    'superseded' => 'Superseded',
                ]),
            ])
            ->recordActions([
                ViewAction::make(),
                Action::make('activate')
                    ->authorize(fn (): bool => FilamentPermission::hasAbility('affiliate.update'))
                    ->label('Activate')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (AffiliateProgramPolicyVersion $record): bool => $record->status === 'draft')
                    ->requiresConfirmation()
                    ->action(function (AffiliateProgramPolicyVersion $record): void {
                        abort_unless(FilamentPermission::hasAbility('affiliate.update'), 403);
                        static::assertTenantProgramAccess((string) $record->program_id);

                        app(ProgramPolicyAdministration::class)->activate((string) $record->getKey());

                        Notification::make()->title('Policy version activated')->success()->send();
                    }),
            ])
            ->defaultSort('version_number', 'desc');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Policy terms')->schema([
                Grid::make(3)->schema([
                    TextEntry::make('program_id')->label('Program')->copyable(),
                    TextEntry::make('version_number')->label('Version'),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('commission_type')->label('Commission Type'),
                    TextEntry::make('commission_value')->label('Commission Value'),
                    TextEntry::make('cookie_lifetime_days')->label('Cookie Lifetime (days)')->placeholder('—'),
                    TextEntry::make('maturity_days')->label('Maturity (days)')->placeholder('—'),
                    TextEntry::make('qualification_event')->label('Qualification Event')->placeholder('—'),
                    TextEntry::make('effective_from')->label('Effective From')->dateTime()->placeholder('—'),
                    TextEntry::make('effective_until')->label('Effective Until')->dateTime()->placeholder('—'),
                ]),
                TextEntry::make('terms_snapshot')
                    ->label('Terms Snapshot')
                    ->formatStateUsing(fn ($state): string => $state ? json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) : '—')
                    ->prose()
                    ->markdown(),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAffiliateProgramPolicyVersions::route('/'),
            'view' => ViewAffiliateProgramPolicyVersion::route('/{record}'),
        ];
    }

    /** @return list<mixed> */
    public static function draftFormSchema(): array
    {
        return [
            Select::make('program_id')
                ->label('Program')
                ->options(function (): array {
                    $panel = Filament::getCurrentPanel();

                    if ($panel?->hasTenancy()) {
                        $tenant = Filament::getTenant();

                        if ($tenant === null || static::tenantContextMismatch($tenant)) {
                            return [];
                        }

                        return AffiliateProgram::query()
                            ->whereMorphedTo('owner', $tenant)
                            ->orderBy('name')
                            ->orderBy('id')
                            ->limit(50)
                            ->pluck('name', 'id')
                            ->all();
                    }

                    return app(ProgramReferenceReader::class)->options(includeGlobal: false);
                })
                ->required()
                ->searchable(),
            Select::make('commission_type')
                ->label('Commission Type')
                ->options([
                    CommissionType::Percentage->value => 'Percentage',
                    CommissionType::Fixed->value => 'Fixed',
                ])
                ->default(CommissionType::Percentage->value)
                ->required(),
            TextInput::make('commission_value')->label('Commission Value')->numeric()->required(),
            TextInput::make('maturity_days')->label('Maturity (days)')->numeric(),
            TextInput::make('qualification_event')->label('Qualification Event')->placeholder('e.g. delivered'),
            Toggle::make('require_acceptance')->label('Require affiliate acceptance')->default(false),
            DateTimePicker::make('effective_from')->label('Effective From'),
        ];
    }
}
