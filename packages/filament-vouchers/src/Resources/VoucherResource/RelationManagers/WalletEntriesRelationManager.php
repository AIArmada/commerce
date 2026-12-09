<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Resources\VoucherResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\FilamentVouchers\Resources\VoucherResource\Tables\WalletEntriesTable;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Features\Wallet\Api\WalletApi;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

use function Filament\authorize;

final class WalletEntriesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'walletEntries';

    protected static ?string $title = 'Wallet Entries';

    protected static ?string $modelLabel = 'wallet entry';

    protected static ?string $pluralModelLabel = 'wallet entries';

    /** @return HasMany<Model, Model> */
    #[Unexposed]
    public function getRelationship(): HasMany
    {
        $ownerRecord = $this->getOwnerRecord();
        $walletClass = app(WalletApi::class)->walletModelClass();

        $query = $walletClass::query()
            ->where('voucher_id', $ownerRecord->getKey())
            ->forOwner(includeGlobal: false);

        return new HasMany($query, $ownerRecord, 'voucher_id', $ownerRecord->getKeyName());
    }

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $voucherClass = app(LifecycleApi::class)->voucherModelClass();

        if (! $ownerRecord instanceof $voucherClass) {
            return false;
        }

        if (static::shouldSkipAuthorization()) {
            return true;
        }

        try {
            return authorize('viewAny', app(WalletApi::class)->walletModelClass(), static::shouldCheckPolicyExistence())->allowed();
        } catch (AuthorizationException $exception) {
            return $exception->toResponse()->allowed();
        }
    }

    public function table(Table $table): Table
    {
        return WalletEntriesTable::configure($table);
    }
}
