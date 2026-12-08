<?php

declare(strict_types=1);

namespace AIArmada\FilamentReferences\Actions;

use AIArmada\FilamentReferences\Resources\ReferenceResource;
use AIArmada\References\Actions\SyncReferenceContributors;
use AIArmada\References\Enums\ReferenceContributorRole;
use AIArmada\References\Enums\ReferenceRecordKind;
use AIArmada\References\Models\Reference;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class ManageReferenceContributors
{
    /** @param Closure(): SyncReferenceContributors $resolveSync */
    public function __construct(private Closure $resolveSync) {}

    public function make(): Action
    {
        return Action::make('syncContributors')
            ->label('Replace contributor role')
            ->requiresConfirmation()
            ->authorize(fn (Reference $record): bool => self::types() !== [] && ReferenceResource::canEdit($record))
            ->modalDescription('Enter the complete contributor ID set for the selected role and type. All previous links for that role are replaced; an empty set removes them.')
            ->schema([
                Select::make('role')
                    ->options(fn (Reference $record): array => self::roles($record))
                    ->required(),
                Select::make('type')->options(fn (): array => self::types())->required(),
                TagsInput::make('ids')->label('Contributor UUIDs')->default([]),
            ])
            ->action(function (Action $action, Reference $record, array $data): void {
                try {
                    $this->sync($record, $data);
                } catch (ValidationException $exception) {
                    Notification::make()->title('Contributors not updated')->body($exception->getMessage())->danger()->send();
                    $action->halt();
                }

                $record->refresh();
                Notification::make()->title('Contributors updated')->success()->send();
            });
    }

    /** @return array<string, string> */
    public static function types(): array
    {
        $types = config('filament-references.features.contributor_types', []);

        return is_array($types) ? array_filter($types, fn (mixed $label, mixed $type): bool => is_string($type) && is_string($label) && mb_trim($type) !== '' && mb_trim($label) !== '', ARRAY_FILTER_USE_BOTH) : [];
    }

    /** @return array<string, string> */
    public static function roles(Reference $record): array
    {
        return collect(ReferenceContributorRole::cases())
            ->filter(fn (ReferenceContributorRole $role): bool => $role !== ReferenceContributorRole::Author || $record->record_kind === ReferenceRecordKind::Work)
            ->mapWithKeys(fn (ReferenceContributorRole $role): array => [$role->value => $role->label()])->all();
    }

    /** @param array<string, mixed> $data */
    public function sync(Reference $record, array $data): void
    {
        abort_if(ReferenceResource::isReadOnly(), 403);
        Gate::forUser(Filament::auth()->user())->authorize('update', $record);

        $ids = $data['ids'] ?? null;

        if (! is_array($ids) || ! array_is_list($ids) || count($ids) > 500) {
            throw ValidationException::withMessages(['ids' => 'Select a list of at most 500 contributor UUIDs.']);
        }

        foreach ($ids as $id) {
            if (! is_string($id) || mb_strlen($id) > 128) {
                throw ValidationException::withMessages(['ids' => 'The contributor selection must contain UUID strings.']);
            }
        }

        $data['ids'] = array_map(static fn (string $id): string => mb_strtolower(mb_trim($id)), $ids);

        $data = Validator::make($data, [
            'role' => ['bail', 'required', 'string', Rule::in(array_keys(self::roles($record)))],
            'type' => ['bail', 'required', 'string', Rule::in(array_keys(self::types()))],
            'ids' => ['present', 'array', 'max:500'],
            'ids.*' => ['bail', 'required', 'string', 'uuid', 'distinct:ignore_case'],
        ])->validate();

        try {
            $this->resolveSync->__invoke()->handle(
                $record,
                ReferenceContributorRole::from($data['role']),
                $data['type'],
                array_values($data['ids']),
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['ids' => 'The contributor selection is invalid or inaccessible for this reference.']);
        }
    }
}
