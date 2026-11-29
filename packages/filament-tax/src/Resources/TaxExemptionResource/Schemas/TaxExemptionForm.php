<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Resources\TaxExemptionResource\Schemas;

use AIArmada\CommerceSupport\Support\ConnectionDriver;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\States\TaxExemptionState\ApprovedState;
use AIArmada\Tax\States\TaxExemptionState\RejectedState;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get as GetFormState;
use Filament\Schemas\Components\Utilities\Set as SetFormState;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Validation\Rules\Unique;

final class TaxExemptionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Group::make()
                    ->schema([
                        Section::make('Customer Information')
                            ->schema([
                                Select::make('exemptable_type')
                                    ->label('Entity Type')
                                    ->options(self::getExemptableTypes())
                                    ->required()
                                    ->live()
                                    ->default(fn (): ?string => array_key_first(self::getExemptableTypes()))
                                    ->afterStateUpdated(function (SetFormState $set): void {
                                        $set('exemptable_id', null);
                                    }),

                                Select::make('exemptable_id')
                                    ->label('Customer/Entity')
                                    ->searchable()
                                    ->required()
                                    ->getSearchResultsUsing(function (string $search, GetFormState $get): array {
                                        $type = $get('exemptable_type');
                                        $class = is_string($type) ? self::resolveExemptableClass($type) : null;

                                        if ($class === null) {
                                            return [];
                                        }

                                        /** @var Builder<Model> $query */
                                        $query = $class::query();
                                        $query = OwnerUiScope::apply($query, includeGlobal: false);
                                        $operator = match (ConnectionDriver::name($query->getConnection())) {
                                            'pgsql' => 'ilike',
                                            default => 'like',
                                        };

                                        if ($class === 'AIArmada\\Customers\\Models\\Customer') {
                                            return $query
                                                ->where(function (Builder $builder) use ($search, $operator): void {
                                                    $builder
                                                        ->where('first_name', $operator, "%{$search}%")
                                                        ->orWhere('last_name', $operator, "%{$search}%")
                                                        ->orWhere('company', $operator, "%{$search}%");
                                                })
                                                ->limit(50)
                                                ->get()
                                                ->mapWithKeys(fn (Model $model): array => [
                                                    (string) $model->getKey() => (string) $model->getAttribute('full_name') . ' (' . (string) $model->getAttribute('email') . ')',
                                                ])
                                                ->toArray();
                                        }

                                        if ($class === 'AIArmada\\Customers\\Features\\Segmentation\\Models\\CustomerGroup') {
                                            return $query
                                                ->where('name', $operator, "%{$search}%")
                                                ->limit(50)
                                                ->pluck('name', 'id')
                                                ->toArray();
                                        }

                                        return $query
                                            ->where(function (Builder $builder) use ($search, $operator): void {
                                                $builder
                                                    ->where('name', $operator, "%{$search}%")
                                                    ->orWhere('email', $operator, "%{$search}%");
                                            })
                                            ->limit(50)
                                            ->get()
                                            ->mapWithKeys(fn (Model $model): array => [
                                                (string) $model->getKey() => (string) ($model->getAttribute('name') ?? $model->getAttribute('email') ?? $model->getKey()),
                                            ])
                                            ->toArray();
                                    })
                                    ->getOptionLabelUsing(function ($value, GetFormState $get): ?string {
                                        $type = $get('exemptable_type');
                                        $class = is_string($type) ? self::resolveExemptableClass($type) : null;

                                        if ($value === null || $class === null) {
                                            return null;
                                        }

                                        /** @var Builder<Model> $query */
                                        $query = $class::query();
                                        $query = OwnerUiScope::apply($query, includeGlobal: false);

                                        $record = $query->whereKey($value)->first();

                                        if (! $record) {
                                            return null;
                                        }

                                        if ($class === 'AIArmada\\Customers\\Models\\Customer') {
                                            return (string) $record->getAttribute('full_name') . ' (' . (string) $record->getAttribute('email') . ')';
                                        }

                                        return (string) ($record->getAttribute('name') ?? $record->getAttribute('email') ?? $record->getKey());
                                    }),

                                Select::make('tax_zone_id')
                                    ->label('Tax Zone')
                                    ->relationship(
                                        'taxZone',
                                        'name',
                                        modifyQueryUsing: fn (Builder $query): Builder => OwnerUiScope::apply($query, includeGlobal: false),
                                    )
                                    ->searchable()
                                    ->preload()
                                    ->placeholder('All Zones')
                                    ->helperText('Leave empty to apply exemption to all zones'),
                            ])
                            ->columns(3),

                        Section::make('Certificate Details')
                            ->schema([
                                TextInput::make('certificate_number')
                                    ->label('Certificate Number')
                                    ->maxLength(100)
                                    ->unique(ignoreRecord: true, modifyRuleUsing: function (Unique $rule): Unique {
                                        $owner = OwnerUiScope::resolveOwner(TaxExemption::class);

                                        if ($owner !== null) {
                                            return $rule
                                                ->where('owner_type', $owner->getMorphClass())
                                                ->where('owner_id', $owner->getKey());
                                        }

                                        return $rule
                                            ->whereNull('owner_type')
                                            ->whereNull('owner_id');
                                    }),

                                FileUpload::make('document_path')
                                    ->label('Certificate Document')
                                    ->acceptedFileTypes(['application/pdf', 'image/*'])
                                    ->maxSize(5120)
                                    ->disk((string) config('filament-tax.certificates.disk', 'local'))
                                    ->directory((string) config('filament-tax.certificates.directory', 'tax-exemptions'))
                                    ->visibility('private')
                                    ->preventFilePathTampering(),

                                Textarea::make('reason')
                                    ->label('Exemption Reason')
                                    ->required()
                                    ->rows(3)
                                    ->columnSpanFull(),
                            ])
                            ->columns(2),

                        Section::make('Validity Period')
                            ->schema([
                                DatePicker::make('starts_at')
                                    ->label('Effective From')
                                    ->default(CarbonImmutable::now())
                                    ->native(false),

                                DatePicker::make('expires_at')
                                    ->label('Expires At')
                                    ->native(false)
                                    ->after('starts_at')
                                    ->helperText('Leave blank for permanent exemption'),
                            ])
                            ->columns(2),
                    ])
                    ->columnSpan(['lg' => 2]),

                Group::make()
                    ->schema([
                        Section::make('Status')
                            ->schema([
                                Placeholder::make('status_info')
                                    ->label('Status Info')
                                    ->content(function (?TaxExemption $record): string {
                                        if (! $record) {
                                            return 'New exemption - pending review';
                                        }

                                        if ($record->expires_at?->isPast()) {
                                            return '⚠️ Expired on ' . $record->expires_at->format('d M Y');
                                        }

                                        if ($record->expires_at?->isBefore(CarbonImmutable::now()->addDays(30))) {
                                            return '⏰ Expiring in ' . $record->expires_at->diffForHumans();
                                        }

                                        if ($record->status instanceof ApprovedState) {
                                            return '✅ Active & Approved';
                                        }

                                        if ($record->status instanceof RejectedState) {
                                            return '❌ Rejected';
                                        }

                                        return '⏳ ' . $record->status->label();
                                    }),

                                Placeholder::make('verified_info')
                                    ->label('Verified')
                                    ->content(function (?TaxExemption $record): string {
                                        if (! $record || ! $record->verified_at) {
                                            return 'Not yet verified';
                                        }

                                        return $record->verified_at->format('d M Y H:i');
                                    }),
                            ]),
                    ])
                    ->columnSpan(['lg' => 1]),
            ])
            ->columns(3);
    }

    /**
     * @return array<string, string>
     */
    public static function getExemptableTypes(): array
    {
        $types = [];

        foreach (self::exemptableClasses() as $class => $label) {
            $types[Relation::getMorphAlias($class) ?? $class] = $label;
        }

        return $types;
    }

    public static function resolveExemptableClass(string $type): ?string
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! array_key_exists($class, self::exemptableClasses())) {
            return null;
        }

        return $class;
    }

    /**
     * @return array<class-string<Model>, string>
     */
    private static function exemptableClasses(): array
    {
        $types = [];

        if (class_exists('AIArmada\\Customers\\Models\\Customer')) {
            $types['AIArmada\\Customers\\Models\\Customer'] = 'Customer';
        }

        if (class_exists('AIArmada\\Customers\\Features\\Segmentation\\Models\\CustomerGroup')) {
            $types['AIArmada\\Customers\\Features\\Segmentation\\Models\\CustomerGroup'] = 'Customer Group';
        }

        return $types;
    }
}
