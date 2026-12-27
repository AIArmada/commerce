<?php

declare(strict_types=1);

namespace AIArmada\FilamentAffiliates\Features\Programs\EntryPoints\Filament\Resources\AffiliateProgramResource\RelationManagers;

use AIArmada\Affiliates\Enums\MembershipStatus;
use AIArmada\Affiliates\Features\Programs\Api\MembershipAdministration;
use AIArmada\Affiliates\Features\Programs\Api\MembershipReviewApi;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership;
use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRelationManagerOwnerContext;
use AIArmada\FilamentAffiliates\Support\AffiliateReferenceProjection;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

use function Filament\authorize;

final class MembershipsRelationManager extends RelationManager
{
    use VerifiesRelationManagerOwnerContext;

    protected static string $relationship = 'memberships';

    #[Unexposed]
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        if (! FilamentGate::allows('view', $ownerRecord)) {
            return false;
        }

        try {
            return authorize('viewAny', AffiliateProgramMembership::class, static::shouldCheckPolicyExistence())->allowed();
        } catch (AuthorizationException $exception) {
            return $exception->toResponse()->allowed();
        }
    }

    public function getRelationship(): Relation
    {
        return $this->getOwnerRecord()->hasMany(AffiliateProgramMembership::class, 'program_id');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->schema([
            Select::make('affiliate_id')
                ->getSearchResultsUsing(fn (string $search): array => AffiliateReferenceProjection::options($search))
                ->getOptionLabelUsing(fn (?string $value): ?string => $value === null ? null : AffiliateReferenceProjection::label($value))
                ->disabledOn('edit')
                ->searchable()
                ->required(),

            Select::make('tier_id')
                ->relationship('tier', 'name', modifyQueryUsing: fn (Builder $query): Builder => $query->where('program_id', $this->getOwnerRecord()->getKey()))
                ->searchable()
                ->placeholder('No tiers configured'),

            Select::make('status')
                ->options(MembershipStatus::class)
                ->required()
                ->default(MembershipStatus::Pending),

            DateTimePicker::make('applied_at')
                ->required()
                ->default(CarbonImmutable::now()),

            DateTimePicker::make('approved_at'),

            DateTimePicker::make('expires_at'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('affiliate_id')
            ->columns([
                TextColumn::make('affiliate_name')
                    ->label('Affiliate')
                    ->searchable(query: fn (Builder $query, string $search): Builder => AffiliateReferenceProjection::search($query, $search)),

                TextColumn::make('tier.name')
                    ->label('Tier')
                    ->placeholder('—'),

                TextColumn::make('status')
                    ->badge(),

                TextColumn::make('applied_at')
                    ->label('Applied')
                    ->dateTime(),

                TextColumn::make('approved_at')
                    ->label('Approved')
                    ->dateTime()
                    ->placeholder('—'),

                TextColumn::make('expires_at')
                    ->label('Expires')
                    ->dateTime()
                    ->placeholder('—'),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => AffiliateReferenceProjection::apply($query)->with('tier'))
            ->emptyStateHeading('No members yet')
            ->emptyStateDescription('Add an affiliate to this program to get started.')
            ->headerActions([
                CreateAction::make()
                    ->authorize(fn (): bool => FilamentGate::allows('update', $this->getOwnerRecord()))
                    ->using(function (array $data): AffiliateProgramMembership {
                        $membership = app(MembershipAdministration::class)->create((string) $data['affiliate_id'], (string) $this->getOwnerRecord()->getKey(), $data);

                        return AffiliateProgramMembership::query()->findOrFail($membership->id);
                    }),
            ])
            ->actions([
                Action::make('approve')
                    ->label('Approve')
                    ->color('success')
                    ->icon('heroicon-o-check-circle')
                    ->authorize(fn (): bool => FilamentGate::allows('update', $this->getOwnerRecord()))
                    ->visible(fn (AffiliateProgramMembership $record): bool => $record->status === MembershipStatus::Pending)
                    ->action(function (AffiliateProgramMembership $record): void {
                        $membershipId = $record->getKey();

                        if ($membershipId === null || ! app(MembershipReviewApi::class)->approve((string) $membershipId)) {
                            return;
                        }

                        Notification::make()
                            ->title('Membership approved')
                            ->success()
                            ->send();
                    }),

                Action::make('reject')
                    ->label('Reject')
                    ->color('danger')
                    ->icon('heroicon-o-x-circle')
                    ->authorize(fn (): bool => FilamentGate::allows('update', $this->getOwnerRecord()))
                    ->visible(fn (AffiliateProgramMembership $record): bool => $record->status === MembershipStatus::Pending)
                    ->action(function (AffiliateProgramMembership $record): void {
                        $membershipId = $record->getKey();

                        if ($membershipId === null || ! app(MembershipReviewApi::class)->reject((string) $membershipId)) {
                            return;
                        }

                        Notification::make()
                            ->title('Membership rejected')
                            ->danger()
                            ->send();
                    }),

                EditAction::make()
                    ->authorize(fn (): bool => FilamentGate::allows('update', $this->getOwnerRecord()))
                    ->using(function (AffiliateProgramMembership $record, array $data): AffiliateProgramMembership {
                        app(MembershipAdministration::class)->update((string) $record->getKey(), $data);

                        return $record->refresh();
                    }),
                DeleteAction::make()
                    ->authorize(fn (): bool => FilamentGate::allows('update', $this->getOwnerRecord()))
                    ->action(fn (AffiliateProgramMembership $record) => app(MembershipAdministration::class)->delete((string) $record->getKey())),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorize(fn (): bool => FilamentGate::allows('update', $this->getOwnerRecord()))
                        ->action(function ($records): void {
                            foreach ($records as $record) {
                                app(MembershipAdministration::class)->delete((string) $record->getKey());
                            }
                        }),
                ]),
            ]);
    }
}
