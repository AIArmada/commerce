<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Payouts\EntryPoints\Filament\Relations;

use AIArmada\Affiliates\Contracts\PayoutProcessorRegistry;
use AIArmada\Affiliates\Enums\PayoutMethodType;
use AIArmada\Affiliates\Features\Payouts\Api\PayoutMethodAdministration;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use Filament\Actions\Action;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;

final class PayoutMethodsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'payoutMethods';

    /** @return HasMany<Model, Model> */
    #[Unexposed]
    public function getRelationship(): HasMany
    {
        /** @var class-string<Model> $methodClass */
        $methodClass = app(PayoutMethodAdministration::class)->payoutMethodModelClass();

        return $this->getOwnerRecord()->hasMany($methodClass, 'affiliate_id');
    }

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('type')
            ->columns([
                TextColumn::make('type')->badge(),
                TextColumn::make('label')
                    ->state(function (Model $record): string {
                        if ($record->getAttribute('type') !== PayoutMethodType::PayPal) {
                            return (string) $record->getAttribute('label');
                        }

                        $maskedDetails = method_exists($record, 'getMaskedDetails') ? $record->getMaskedDetails() : [];
                        $email = is_array($maskedDetails) ? ($maskedDetails['email'] ?? null) : null;

                        return is_scalar($email) && (string) $email !== '' ? (string) $email : 'PayPal';
                    }),
                IconColumn::make('verified_at')->label('Verified')->boolean(),
                IconColumn::make('is_default')->label('Default')->boolean(),
                TextColumn::make('updated_at')->label('Updated')->dateTime()->sortable(),
            ])
            ->headerActions([
                Action::make('createMethod')
                    ->label('Add method')
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->schema([...$this->methodFields(), Toggle::make('is_default')->default(false)])
                    ->action(function (array $data): void {
                        Gate::authorize('update', $this->getOwnerRecord());
                        app(PayoutMethodAdministration::class)->create((string) $this->getOwnerRecord()->getKey(), (string) $data['type'], $data['details'], (bool) ($data['is_default'] ?? false));
                    }),
            ])
            ->recordActions([
                Action::make('replaceMethod')
                    ->label('Edit')
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->fillForm(function (Model $record): array {
                        Gate::authorize('update', $this->getOwnerRecord());
                        $type = $record->getAttribute('type');

                        return ['type' => $type instanceof PayoutMethodType ? $type->value : (string) $type, 'details' => $record->getAttribute('details')];
                    })
                    ->schema($this->methodFields())
                    ->action(function (Model $record, array $data): void {
                        Gate::authorize('update', $this->getOwnerRecord());
                        app(PayoutMethodAdministration::class)->replace((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey(), (string) $data['type'], $data['details']);
                    }),
                Action::make('verifyMethod')
                    ->label('Verify')
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->visible(fn (Model $record): bool => $record->getAttribute('verified_at') === null)
                    ->requiresConfirmation()
                    ->action(function (Model $record): void {
                        Gate::authorize('update', $this->getOwnerRecord());
                        app(PayoutMethodAdministration::class)->verify((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey());
                    }),
                Action::make('selectDefault')
                    ->label('Set default')
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->visible(fn (Model $record): bool => ! $record->getAttribute('is_default'))
                    ->requiresConfirmation()
                    ->action(function (Model $record): void {
                        Gate::authorize('update', $this->getOwnerRecord());
                        app(PayoutMethodAdministration::class)->selectDefault((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey());
                    }),
                Action::make('removeMethod')
                    ->label('Remove')
                    ->color('danger')
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->requiresConfirmation()
                    ->action(function (Model $record): void {
                        Gate::authorize('update', $this->getOwnerRecord());
                        app(PayoutMethodAdministration::class)->remove((string) $this->getOwnerRecord()->getKey(), (string) $record->getKey());
                    }),
            ]);
    }

    /** @return array<int, Select|KeyValue> */
    private function methodFields(): array
    {
        return [
            Select::make('type')
                ->options(collect(PayoutMethodType::cases())
                    ->filter(fn (PayoutMethodType $type): bool => app(PayoutProcessorRegistry::class)->hasProcessor($type->value))
                    ->mapWithKeys(fn (PayoutMethodType $type): array => [$type->value => $type->label()])
                    ->all())
                ->required(),
            KeyValue::make('details')->required(),
        ];
    }
}
