<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Identity\EntryPoints\Filament\Resources\AffiliateResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\FilamentVouchers\Resources\VoucherResource;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

use function Filament\authorize;

final class VouchersRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'vouchers';

    protected static ?string $title = 'Vouchers';

    /** @return HasMany<Model, Model> */
    #[Unexposed]
    public function getRelationship(): HasMany
    {
        $owner = $this->getOwnerRecord();
        $voucherClass = ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherModelClass());
        $relation = $owner->hasMany($voucherClass, 'affiliate_id');

        $config = OwnerScopeConfigFactory::forModelClass($voucherClass);
        $ownerConfig = OwnerScopeConfigFactory::forModelClass($owner::class);

        if ($config->enabled) {
            $relation->where($config->ownerTypeColumn, $owner->getAttribute($ownerConfig->ownerTypeColumn))
                ->where($config->ownerIdColumn, $owner->getAttribute($ownerConfig->ownerIdColumn));
        }

        return $relation;
    }

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! interface_exists(LifecycleApi::class) || ! class_exists(VoucherResource::class)) {
            return false;
        }

        if (static::shouldSkipAuthorization()) {
            return true;
        }

        try {
            return authorize('viewAny', ModelClassGuard::assertModelClass(app(LifecycleApi::class)->voucherModelClass()), static::shouldCheckPolicyExistence())->allowed();
        } catch (AuthorizationException $exception) {
            return $exception->toResponse()->allowed();
        }
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('code')
            ->columns([
                TextColumn::make('code')
                    ->label('Code')
                    ->searchable()
                    ->sortable()
                    ->copyable(),

                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (VoucherType | string $state): string => $state instanceof VoucherType ? $state->label() : VoucherType::from($state)->label())
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(static function (mixed $state): string {
                        $status = is_string($state) ? $state : (is_object($state) ? $state::class : (string) $state);

                        return match (app(LifecycleApi::class)->voucherStatusKey($status)) {
                            'active' => 'success',
                            'paused' => 'warning',
                            'expired' => 'danger',
                            default => 'gray',
                        };
                    })
                    ->formatStateUsing(static fn (mixed $state): string => app(LifecycleApi::class)->voucherStatusLabel(is_string($state) ? $state : (is_object($state) ? $state::class : (string) $state)))
                    ->sortable(),
            ])
            ->actions([
                Action::make('edit')
                    ->label('Edit')
                    ->icon('heroicon-o-pencil')
                    ->url(fn (Model $record): string => VoucherResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (Model $record): bool => VoucherResource::canEdit($record))
                    ->openUrlInNewTab(),
            ])
            ->emptyStateHeading('No vouchers linked to this affiliate');
    }
}
