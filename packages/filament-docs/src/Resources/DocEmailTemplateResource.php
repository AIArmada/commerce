<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerUniqueRule;
use AIArmada\Docs\Data\DocType;
use AIArmada\Docs\Features\Delivery\Api\DeliveryApi;
use AIArmada\FilamentDocs\Support\DocPermissions;
use AIArmada\FilamentDocs\Support\DocsOwnerScope;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

final class DocEmailTemplateResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(DeliveryApi::class)->emailTemplateModelClass());
    }

    protected static ?string $tenantOwnershipRelationshipName = 'owner';

    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedEnvelope;

    protected static ?string $navigationLabel = 'Email Templates';

    protected static ?string $modelLabel = 'Email Template';

    protected static ?string $pluralModelLabel = 'Email Templates';

    public static function canViewAny(): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'viewAny');
    }

    public static function canView(Model $record): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'view');
    }

    public static function canCreate(): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'create');
    }

    public static function canEdit(Model $record): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'update');
    }

    public static function canDelete(Model $record): bool
    {
        return DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'delete');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Section::make('Template Settings')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                TextInput::make('name')
                                    ->required()
                                    ->maxLength(255),

                                TextInput::make('slug')
                                    ->required()
                                    ->maxLength(255)
                                    ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule): Unique => OwnerUniqueRule::scopeToOwner($rule, ModelClassGuard::assertModelClass(app(DeliveryApi::class)->emailTemplateModelClass()))),

                                Select::make('doc_type')
                                    ->label('Document Type')
                                    ->options(collect(DocType::cases())
                                        ->mapWithKeys(fn ($type) => [$type->value => $type->label()])
                                        ->all())
                                    ->required(),

                                Select::make('trigger')
                                    ->options([
                                        'send' => 'When document is sent',
                                        'due_soon' => 'Upcoming due date reminder',
                                        'reminder' => 'Payment reminder',
                                        'overdue' => 'When overdue',
                                        'paid' => 'When paid',
                                        'created' => 'When created',
                                    ])
                                    ->required(),

                                Toggle::make('is_active')
                                    ->label('Active')
                                    ->default(true),
                            ]),
                    ]),

                Section::make('Email Content')
                    ->schema([
                        TextInput::make('subject')
                            ->required()
                            ->maxLength(255)
                            ->helperText('Variables: {{doc_number}}, {{customer_name}}, {{total}}, {{due_date}}, {{company_name}}')
                            ->columnSpanFull(),

                        RichEditor::make('body')
                            ->required()
                            ->helperText('Variables: {{doc_number}}, {{customer_name}}, {{total}}, {{currency}}, {{due_date}}, {{issue_date}}, {{company_name}}')
                            ->columnSpanFull(),
                    ]),

                Section::make('Available Variables')
                    ->schema([
                        Text::make('variables')
                            ->content('
                                • {{doc_number}} - Document number
                                • {{doc_type}} - Document type
                                • {{customer_name}} - Customer name
                                • {{total}} - Total amount
                                • {{currency}} - Currency code
                                • {{due_date}} - Due date
                                • {{issue_date}} - Issue date
                                • {{company_name}} - Your company name
                            '),
                    ])
                    ->collapsed(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('doc_type')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => ucfirst(str_replace('_', ' ', $state))),

                TextColumn::make('trigger')
                    ->badge()
                    ->color('info'),

                TextColumn::make('subject')
                    ->limit(40)
                    ->searchable(),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('doc_type')
                    ->options(collect(DocType::cases())
                        ->mapWithKeys(fn ($type) => [$type->value => $type->label()])
                        ->all()),

                SelectFilter::make('trigger')
                    ->options([
                        'send' => 'When document is sent',
                        'due_soon' => 'Upcoming due date reminder',
                        'reminder' => 'Payment reminder',
                        'overdue' => 'When overdue',
                        'paid' => 'When paid',
                        'created' => 'When created',
                    ]),

                TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('duplicate')
                    ->icon('heroicon-o-document-duplicate')
                    ->authorize(fn (Model $record): bool => self::canCreate() && self::canView($record))
                    ->action(fn (Model $record): Model => self::duplicateTemplate($record)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('delete_selected')
                        ->label('Delete Selected')
                        ->icon(Heroicon::OutlinedTrash)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->authorize(fn (): bool => DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'delete'))
                        ->action(function (Collection $records): void {
                            abort_unless(DocPermissions::allows(DocPermissions::DOCUMENT_EMAIL_TEMPLATE, 'delete'), 403);
                            app(DeliveryApi::class)->deleteEmailTemplates(array_values(array_map('strval', $records->modelKeys())));
                        }),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => DocEmailTemplateResource\Pages\ListDocEmailTemplates::route('/'),
            'create' => DocEmailTemplateResource\Pages\CreateDocEmailTemplate::route('/create'),
            'edit' => DocEmailTemplateResource\Pages\EditDocEmailTemplate::route('/{record}/edit'),
        ];
    }

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-docs.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        return config('filament-docs.resources.navigation_sort.email_templates', 91);
    }

    public static function getEloquentQuery(): EloquentBuilder
    {
        $query = parent::getEloquentQuery();

        return OwnerUiScope::apply($query, includeGlobal: false);
    }

    public static function duplicateTemplate(Model $record): Model
    {
        abort_unless(self::canCreate() && self::canView($record), 403);
        DocsOwnerScope::assertCanMutateRecord($record, 'Email template not found.');

        $id = app(DeliveryApi::class)->duplicateEmailTemplate((string) $record->getKey());
        $model = static::getModel();
        $copy = $model::query()->findOrFail($id);

        Notification::make()
            ->title('Email template duplicated')
            ->success()
            ->send();

        return $copy;
    }
}
