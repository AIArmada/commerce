<?php

declare(strict_types=1);

namespace AIArmada\FilamentJnt\Resources;

use AIArmada\CommerceSupport\Features\Webhooks\Api\ReadWebhookCalls;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource\Pages\ListJntWebhookLogs;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource\Pages\ViewJntWebhookLog;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource\Schemas\JntWebhookLogInfolist;
use AIArmada\FilamentJnt\Resources\JntWebhookLogResource\Tables\JntWebhookLogTable;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Override;

final class JntWebhookLogResource extends BaseJntResource
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedBolt;

    protected static ?string $modelLabel = 'Webhook Log';

    protected static ?string $pluralModelLabel = 'Webhook Logs';

    protected static ?string $recordTitleAttribute = 'tracking_number';

    /**
     * @return class-string<Model>
     */
    #[Override]
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(ReadWebhookCalls::class)->modelClass());
    }

    protected static function ownerScopeConfigKey(): string
    {
        return 'jnt.owner';
    }

    /**
     * @return Builder<Model>
     */
    #[Override]
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('name', 'jnt.webhooks.status');
    }

    #[Override]
    public static function table(Table $table): Table
    {
        return JntWebhookLogTable::configure($table);
    }

    #[Override]
    public static function infolist(Schema $schema): Schema
    {
        return JntWebhookLogInfolist::configure($schema);
    }

    public static function getGloballySearchableAttributes(): array
    {
        return [
            'tracking_number',
            'order_reference',
            'processing_status',
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListJntWebhookLogs::route('/'),
            'view' => ViewJntWebhookLog::route('/{record}'),
        ];
    }

    protected static function navigationSortKey(): string
    {
        return 'webhook_logs';
    }
}
