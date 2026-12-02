<?php

declare(strict_types=1);

namespace AIArmada\FilamentTicketing\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Ticketing\Support\TicketableTypeRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final readonly class ValidateTicketableReference
{
    public function __construct(private TicketableTypeRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(array $data): array
    {
        $type = $data['ticketable_type'] ?? null;
        $id = $data['ticketable_id'] ?? null;

        if (! is_string($type) || $type === '' || (! is_string($id) && ! is_int($id)) || (string) $id === '') {
            throw ValidationException::withMessages([
                'ticketable' => 'Select a ticketable record.',
            ]);
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! in_array($class, $this->registry->all(), true)) {
            throw ValidationException::withMessages([
                'ticketable' => 'The selected ticketable type is not allowed.',
            ]);
        }

        if (in_array(HasUuids::class, class_uses_recursive($class), true) && (! is_string($id) || ! Str::isUuid($id))) {
            throw ValidationException::withMessages([
                'ticketable' => 'The selected ticketable record is not writable in the current owner scope.',
            ]);
        }

        /** @var Builder<Model> $query */
        $query = $class::query();

        $record = $query->whereKey((string) $id)->first();

        if (! $record instanceof Model || ! OwnerUiScope::canMutateHost($record)) {
            throw ValidationException::withMessages([
                'ticketable' => 'The selected ticketable record is not writable in the current owner scope.',
            ]);
        }

        $data['ticketable_type'] = $record->getMorphClass();
        $data['ticketable_id'] = (string) $record->getKey();

        return $data;
    }
}
