<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Affiliations\Actions;

use AIArmada\Persons\Features\Affiliations\Api\AffiliationSubjectValidator;
use AIArmada\Persons\Features\Affiliations\Data\AffiliationPatchData;
use AIArmada\Persons\Features\Affiliations\Data\InstitutionAffiliationData;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\PersonsModelReferenceGuard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class SyncPersonAffiliationsAction
{
    public function __construct(
        private SaveAffiliation $writer,
        private PersonsModelReferenceGuard $guard,
    ) {}

    /** @param list<InstitutionAffiliationData> $rows */
    public function handle(Person $person, array $rows, AffiliationSubjectValidator $validator): void
    {
        $selected = [];
        $primary = false;

        foreach ($rows as $row) {
            if (isset($selected[$row->institutionId]) || ($row->isPrimary && $primary)) {
                throw new InvalidArgumentException('Duplicate institutions or primary selections are not allowed.');
            }

            $selected[$row->institutionId] = $row;
            $primary = $primary || $row->isPrimary;
        }

        $person->getConnection()->transaction(function () use ($person, $selected, $validator): void {
            $this->lock($person);
            $validator->assertValid($person->getMorphClass(), (string) $person->getKey(), array_keys($selected));

            $existing = $this->query($person)->whereNotNull('institution_id')->orderBy('id')->lockForUpdate()->get();
            $byInstitution = $existing->groupBy('institution_id');

            foreach (array_keys($selected) as $institutionId) {
                if (($byInstitution->get($institutionId)?->count() ?? 0) > 1) {
                    throw new InvalidArgumentException('A selected institution has multiple affiliations; select records explicitly.');
                }
            }

            foreach ($existing as $record) {
                if (! isset($selected[(string) $record->institution_id])) {
                    $this->writer->delete($person, $record);
                }
            }

            foreach ($selected as $institutionId => $row) {
                $record = $byInstitution->get($institutionId)?->first();
                $attributes = ['position' => $row->position, 'is_primary' => $row->isPrimary];

                if ($record instanceof Affiliation) {
                    $this->writer->update($person, $record, $attributes);
                } else {
                    $this->writer->create($person, [
                        ...$attributes,
                        'institution_id' => $institutionId,
                        'affiliation_type' => $row->newType,
                    ]);
                }
            }
        });
    }

    public function attach(Person $person, string $institutionId, AffiliationPatchData $data, AffiliationSubjectValidator $validator): Affiliation
    {
        $this->assertUuid($institutionId);

        if ($data->type === null) {
            throw new InvalidArgumentException('A new affiliation requires a type.');
        }

        return $person->getConnection()->transaction(function () use ($person, $institutionId, $data, $validator): Affiliation {
            $this->lock($person);
            $validator->assertValid($person->getMorphClass(), (string) $person->getKey(), [$institutionId]);

            return $this->writer->create($person, [
                ...$data->attributes(),
                'institution_id' => $institutionId,
                'is_primary' => $data->isPrimary ?? false,
            ]);
        });
    }

    public function update(Person $person, string $affiliationId, AffiliationPatchData $data): Affiliation
    {
        $this->assertUuid($affiliationId);

        return $person->getConnection()->transaction(function () use ($person, $affiliationId, $data): Affiliation {
            $this->lock($person);
            $record = $this->query($person)->whereKey($affiliationId)->lockForUpdate()->firstOrFail();

            return $this->writer->update($person, $record, $data->attributes());
        });
    }

    public function updateForInstitution(Person $person, string $institutionId, AffiliationPatchData $data): Affiliation
    {
        $this->assertUuid($institutionId);

        return $person->getConnection()->transaction(function () use ($person, $institutionId, $data): Affiliation {
            $this->lock($person);
            $record = $this->query($person)->where('institution_id', $institutionId)->lockForUpdate()->sole();

            return $this->writer->update($person, $record, $data->attributes());
        });
    }

    /** @param list<string> $institutionIds */
    public function detach(Person $person, array $institutionIds): int
    {
        return $this->deleteByIds($person, 'institution_id', $institutionIds);
    }

    /** @param list<string> $affiliationIds */
    public function deleteRecords(Person $person, array $affiliationIds): int
    {
        return $this->deleteByIds($person, 'id', $affiliationIds);
    }

    /** @param list<string> $ids */
    private function deleteByIds(Person $person, string $column, array $ids): int
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));

        if ($ids === []) {
            return 0;
        }

        return $person->getConnection()->transaction(function () use ($person, $column, $ids): int {
            $this->lock($person);
            $count = 0;

            foreach (array_chunk($ids, 500) as $batch) {
                foreach ($this->query($person)->whereIn($column, $batch)->orderBy('id')->lockForUpdate()->get() as $record) {
                    $this->writer->delete($person, $record);
                    $count++;
                }
            }

            return $count;
        });
    }

    private function assertUuid(string $id): void
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('A valid affiliation identifier is required.');
        }
    }

    private function lock(Person $person): void
    {
        $this->guard->lockTarget($person, new Affiliation);
    }

    /** @return Builder<Affiliation> */
    private function query(Person $person): Builder
    {
        return Affiliation::query()
            ->where('affiliatable_type', $person->getMorphClass())
            ->where('affiliatable_id', $person->getKey());
    }
}
