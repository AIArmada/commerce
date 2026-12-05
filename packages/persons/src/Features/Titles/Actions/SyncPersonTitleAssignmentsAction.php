<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Actions;

use AIArmada\Persons\Features\Titles\Data\TitleAssignmentData;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\PersonsModelReferenceGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class SyncPersonTitleAssignmentsAction
{
    public function __construct(
        private AssignTitleAction $assignments,
        private PersonsModelReferenceGuard $guard,
    ) {}

    /** @param list<TitleAssignmentData> $rows */
    public function handle(Person $person, array $rows): void
    {
        $titleIds = array_map(static fn (TitleAssignmentData $row): string => $row->titleId, $rows);

        if (count($titleIds) !== count(array_unique($titleIds))) {
            throw new InvalidArgumentException('Duplicate title assignments are not allowed.');
        }

        $person->getConnection()->transaction(function () use ($person, $rows, $titleIds): void {
            $this->guard->lockTarget($person, new TitleAssignment);
            $this->lockTitles($titleIds);

            $existing = $this->existing($person)->keyBy('id');
            $byTitle = $existing->keyBy('title_id');
            $retained = [];

            foreach ($rows as $row) {
                $assignment = $row->id === null ? $byTitle->get($row->titleId) : $existing->get($row->id);

                if ($row->id !== null && ! $assignment instanceof TitleAssignment) {
                    throw new InvalidArgumentException('The selected assignment does not belong to this person.');
                }

                if ($assignment instanceof TitleAssignment) {
                    if (isset($retained[$assignment->id])) {
                        throw new InvalidArgumentException('Duplicate assignment identifiers are not allowed.');
                    }

                    $occupant = $byTitle->get($row->titleId);

                    if ($occupant instanceof TitleAssignment && ! $occupant->is($assignment)) {
                        throw new InvalidArgumentException('The selected title already belongs to another assignment.');
                    }

                    $retained[$assignment->id] = true;
                }
            }

            $this->removeUnretained($person, $existing, $retained);

            foreach ($rows as $row) {
                $assignment = $row->id === null ? $byTitle->get($row->titleId) : $existing->get($row->id);

                if ($assignment instanceof TitleAssignment) {
                    $this->assignments->update($person, $assignment, ['title_id' => $row->titleId, ...$row->attributes()]);
                } else {
                    $this->assignments->execute($person, $row->titleId, $row->attributes());
                }
            }
        });
    }

    /** @param list<string> $titleIds */
    public function handleIds(Person $person, array $titleIds): void
    {
        foreach ($titleIds as $titleId) {
            if (! Str::isUuid($titleId)) {
                throw new InvalidArgumentException('Title identifiers must be valid UUIDs.');
            }
        }

        $titleIds = array_values(array_unique($titleIds));

        $person->getConnection()->transaction(function () use ($person, $titleIds): void {
            $this->guard->lockTarget($person, new TitleAssignment);
            $this->lockTitles($titleIds);

            $existing = $this->existing($person);
            $byTitle = $existing->keyBy('title_id');
            $retained = [];

            foreach ($titleIds as $titleId) {
                $assignment = $byTitle->get($titleId);

                if ($assignment instanceof TitleAssignment) {
                    $retained[$assignment->id] = true;
                } else {
                    $this->assignments->execute($person, $titleId);
                }
            }

            $this->removeUnretained($person, $existing, $retained);
        });
    }

    /** @param list<string> $titleIds */
    private function lockTitles(array $titleIds): void
    {
        if ($titleIds === []) {
            return;
        }

        $lockedIds = Title::query()->whereKey($titleIds)->orderBy('id')->sharedLock()->pluck('id')->all();

        if (count($lockedIds) !== count($titleIds)) {
            throw new InvalidArgumentException('A selected title does not exist.');
        }
    }

    /** @return Collection<int, TitleAssignment> */
    private function existing(Person $person): Collection
    {
        return TitleAssignment::query()
            ->where('titleable_type', $person->getMorphClass())
            ->where('titleable_id', $person->getKey())
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * @param  iterable<TitleAssignment>  $existing
     * @param  array<string, true>  $retained
     */
    private function removeUnretained(Person $person, iterable $existing, array $retained): void
    {
        foreach ($existing as $assignment) {
            if (! isset($retained[$assignment->id]) && ! $this->assignments->delete($person, $assignment)) {
                throw new RuntimeException('Title assignment deletion was cancelled.');
            }
        }
    }
}
