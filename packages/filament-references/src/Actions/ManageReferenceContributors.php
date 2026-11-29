<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Actions;

use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\References\Actions\SyncReferenceContributors;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Models\Reference;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ManageReferenceContributors
{
    public static function make(): Action
    {
        return Action::make('syncContributors')
            ->label('Replace contributor role')
            ->authorize(fn (Reference $record): bool => self::types() !== [] && ReferenceResource::canEdit($record))
            ->modalDescription('Enter the complete contributor ID set for the selected role and type. All previous links for that role are replaced; an empty set removes them.')
            ->schema([
                Select::make('role')
                    ->options(fn (Reference $record): array => collect(ReferenceContributorRole::cases())
                        ->filter(fn (ReferenceContributorRole $role): bool => $role !== ReferenceContributorRole::Author || $record->record_kind === ReferenceRecordKind::Work)
                        ->mapWithKeys(fn (ReferenceContributorRole $role): array => [$role->value => $role->label()])->all())
                    ->required(),
                Select::make('type')->options(fn (): array => self::types())->required(),
                TagsInput::make('ids')->label('Contributor UUIDs'),
            ])
            ->action(function (Reference $record, array $data): void {
                abort_if(ReferenceResource::isReadOnly(), 403);
                Gate::authorize('update', $record);
                self::sync($record, $data);
            });
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        $types = config('filament-references.features.contributor_types', []);

        return is_array($types) ? array_filter($types, fn (mixed $label, mixed $type): bool => is_string($type) && is_string($label), ARRAY_FILTER_USE_BOTH) : [];
    }

    /** @param array<string, mixed> $data */
    public static function sync(Reference $record, array $data): void
    {
        abort_if(ReferenceResource::isReadOnly(), 403);
        Gate::authorize('update', $record);

        $data = Validator::make($data, [
            'role' => ['required', Rule::enum(ReferenceContributorRole::class)],
            'type' => ['required', Rule::in(array_keys(self::types()))],
            'ids' => ['nullable', 'array', 'max:500'],
            'ids.*' => ['required', 'uuid', 'distinct'],
        ])->validate();

        try {
            app(SyncReferenceContributors::class)->handle(
                $record,
                ReferenceContributorRole::from($data['role']),
                $data['type'],
                array_values($data['ids'] ?? []),
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['ids' => 'The contributor selection is invalid or inaccessible for this reference.']);
        }
    }
}
