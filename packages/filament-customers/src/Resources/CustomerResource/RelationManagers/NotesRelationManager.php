<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Resources\CustomerResource\RelationManagers;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Customers\Features\Identity\Api\IdentityApi;
use AIArmada\Customers\Models\Customer;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\LazyCollection;
use InvalidArgumentException;
use Throwable;

class NotesRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'notes';

    protected static ?string $recordTitleAttribute = 'content';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->schema([
                Forms\Components\Textarea::make('content')
                    ->label('Note')
                    ->required()
                    ->maxLength(5000)
                    ->rows(4)
                    ->columnSpanFull(),

                Forms\Components\Toggle::make('is_internal')
                    ->label('Internal Note')
                    ->helperText('Internal notes are not visible to the customer')
                    ->default(true),

                Forms\Components\Toggle::make('is_pinned')
                    ->label('Pin Note')
                    ->helperText('Pinned notes appear at the top'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('content')
            ->modifyQueryUsing(fn ($query) => $query->with('createdBy'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\IconColumn::make('is_pinned')
                    ->label('')
                    ->icon(fn ($state) => $state ? 'heroicon-s-star' : null)
                    ->color('warning')
                    ->width('40px'),

                Tables\Columns\TextColumn::make('content')
                    ->label('Note')
                    ->limit(100)
                    ->searchable()
                    ->wrap(),

                Tables\Columns\IconColumn::make('is_internal')
                    ->label('Internal')
                    ->boolean(),

                Tables\Columns\TextColumn::make('createdBy.name')
                    ->label('By')
                    ->placeholder('System'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\TernaryFilter::make('is_internal')
                    ->label('Note Type')
                    ->trueLabel('Internal Only')
                    ->falseLabel('Customer Visible'),

                Tables\Filters\TernaryFilter::make('is_pinned')
                    ->label('Pinned'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->using(function (array $data): Model {
                        $user = Filament::auth()->user();
                        abort_if($user === null, 403);
                        $noteModel = ModelClassGuard::assertModelClass(app(IdentityApi::class)->customerNoteModelClass());
                        Gate::forUser($user)->authorize('create', $noteModel);

                        $note = app(IdentityApi::class)->createCustomerNote(
                            (string) $this->customer()->getKey(),
                            $data,
                            (string) $user->getAuthIdentifier(),
                        );

                        return $this->relatedRecord($note->id);
                    }),
            ])
            ->actions([
                Action::make('pin')
                    ->icon('heroicon-o-star')
                    ->action(function (Model $record): void {
                        $user = Filament::auth()->user();

                        if ($user === null) {
                            abort(403);
                        }

                        Gate::forUser($user)->authorize('update', $record);

                        app(IdentityApi::class)->updateCustomerNote((string) $this->customer()->getKey(), (string) $record->getKey(), ['is_pinned' => true]);
                    })
                    ->visible(fn ($record) => ! $record->getAttribute('is_pinned')),
                Action::make('unpin')
                    ->icon('heroicon-s-star')
                    ->color('warning')
                    ->action(function (Model $record): void {
                        $user = Filament::auth()->user();

                        if ($user === null) {
                            abort(403);
                        }

                        Gate::forUser($user)->authorize('update', $record);

                        app(IdentityApi::class)->updateCustomerNote((string) $this->customer()->getKey(), (string) $record->getKey(), ['is_pinned' => false]);
                    })
                    ->visible(fn ($record) => $record->getAttribute('is_pinned')),
                EditAction::make()
                    ->using(function (Model $record, array $data): Model {
                        $user = Filament::auth()->user();
                        abort_if($user === null, 403);
                        Gate::forUser($user)->authorize('update', $record);

                        app(IdentityApi::class)->updateCustomerNote((string) $this->customer()->getKey(), (string) $record->getKey(), $data);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->using(fn (Model $record): bool => $this->deleteNote($record)),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()->using(function (DeleteBulkAction $action, Collection | LazyCollection $records): void {
                        foreach ($records as $record) {
                            try {
                                if (! $record instanceof Model || ! $this->deleteNote($record)) {
                                    $action->reportBulkProcessingFailure();
                                }
                            } catch (Throwable $exception) {
                                $action->reportBulkProcessingFailure();
                                report($exception);
                            }
                        }
                    }),
                ]),
            ]);
    }

    private function deleteNote(Model $record): bool
    {
        $user = Filament::auth()->user();
        abort_if($user === null, 403);
        Gate::forUser($user)->authorize('delete', $record);

        return app(IdentityApi::class)->deleteCustomerNote((string) $this->customer()->getKey(), (string) $record->getKey());
    }

    private function relatedRecord(string $id): Model
    {
        $relationship = $this->getRelationship();

        if ($relationship instanceof Relation) {
            return $relationship->getQuery()->findOrFail($id);
        }

        return $relationship->findOrFail($id);
    }

    private function customer(): Customer
    {
        $record = $this->getOwnerRecord();

        if (! $record instanceof Customer) {
            throw new InvalidArgumentException('Invalid customer record.');
        }

        return $record;
    }
}
