<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Testimonials\EntryPoints\Filament\Resources;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\Feedback\Enums\FeedbackTestimonialStatus;
use AIArmada\Feedback\Features\Testimonials\Api\TestimonialsApi;
use AIArmada\FilamentFeedback\Features\Testimonials\EntryPoints\Filament\Exports\FeedbackTestimonialsExport;
use Filament\Actions\Action;
use Filament\Actions\ExportBulkAction;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

final class FeedbackTestimonialResource extends Resource
{
    /**
     * @return class-string<Model>
     */
    public static function getModel(): string
    {
        return ModelClassGuard::assertModelClass(app(TestimonialsApi::class)->testimonialModelClass()());
    }

    public static function getNavigationGroup(): ?string
    {
        return config('filament-feedback.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-feedback.resources.navigation_sort.feedback_testimonial');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function getNavigationIcon(): string
    {
        return 'heroicon-o-star';
    }

    public static function getEloquentQuery(): Builder
    {
        return OwnerUiScope::apply(parent::getEloquentQuery(), includeGlobal: false);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('display_name')
                    ->label('Name')
                    ->searchable(),
                Tables\Columns\TextColumn::make('quote')
                    ->limit(80),
                Tables\Columns\TextColumn::make('rating')
                    ->numeric(2),
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (FeedbackTestimonialStatus | string $state): string => $state instanceof FeedbackTestimonialStatus ? $state->label() : $state)
                    ->color(fn (FeedbackTestimonialStatus | string $state): string => match ($state instanceof FeedbackTestimonialStatus ? $state->value : $state) {
                        'pending' => 'gray',
                        'approved' => 'info',
                        'rejected' => 'danger',
                        'published' => 'success',
                        'hidden' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('permission_given_at')
                    ->dateTime(),
                Tables\Columns\TextColumn::make('published_at')
                    ->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(FeedbackTestimonialStatus::options()),
            ])
            ->actions([
                Action::make('approve')
                    ->label('Approve')
                    ->icon('heroicon-o-check')
                    ->color('success')
                    ->action(function (Model $record): void {
                        app(TestimonialsApi::class)->approveTestimonial((string) $record->getKey());
                    })
                    ->authorize('approve')
                    ->visible(fn (Model $record): bool => in_array($record->getAttribute('status'), [FeedbackTestimonialStatus::Pending, FeedbackTestimonialStatus::Hidden], true))
                    ->requiresConfirmation(),
                Action::make('reject')
                    ->label('Reject')
                    ->icon('heroicon-o-x-mark')
                    ->color('danger')
                    ->action(function (Model $record): void {
                        app(TestimonialsApi::class)->rejectTestimonial((string) $record->getKey());
                    })
                    ->authorize('reject')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === FeedbackTestimonialStatus::Pending)
                    ->requiresConfirmation(),
                Action::make('publish')
                    ->label('Publish')
                    ->icon('heroicon-o-globe-alt')
                    ->color('success')
                    ->action(function (Model $record): void {
                        app(TestimonialsApi::class)->publishTestimonial((string) $record->getKey());
                    })
                    ->authorize('publish')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === FeedbackTestimonialStatus::Approved && $record->getAttribute('permission_given_at') !== null)
                    ->requiresConfirmation(),
                Action::make('hide')
                    ->label('Hide')
                    ->icon('heroicon-o-eye-slash')
                    ->color('warning')
                    ->action(function (Model $record): void {
                        app(TestimonialsApi::class)->hideTestimonial((string) $record->getKey());
                    })
                    ->authorize('hide')
                    ->visible(fn (Model $record): bool => $record->getAttribute('status') === FeedbackTestimonialStatus::Published)
                    ->requiresConfirmation(),
            ])
            ->bulkActions([
                ExportBulkAction::make()
                    ->exporter(FeedbackTestimonialsExport::class)
                    ->authorize(fn (): bool => Gate::allows('export', app(TestimonialsApi::class)->testimonialModelClass())),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => FeedbackTestimonialResource\Pages\ListFeedbackTestimonials::route('/'),
        ];
    }
}
