<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Identity\Actions;

use AIArmada\Persons\Features\Identity\Data\PersonNameData;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\PersonsModelReferenceGuard;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class SyncPersonNamesAction
{
    public function __construct(
        private SavePersonName $writer,
        private PersonsModelReferenceGuard $guard,
    ) {}

    /** @param list<PersonNameData> $rows */
    public function handle(Person $person, array $rows, string $locale): void
    {
        $locale = $this->locale($locale);
        $seen = [];

        foreach ($rows as $row) {
            if ($row->nameType === null || $row->fullName === null) {
                throw new InvalidArgumentException('Replacement names require a name type and full name.');
            }

            if ($row->id !== null && isset($seen[$row->id])) {
                throw new InvalidArgumentException('Duplicate name identifiers are not allowed.');
            }

            if ($row->id !== null) {
                $seen[$row->id] = true;
            }
        }

        $person->getConnection()->transaction(function () use ($person, $rows, $locale, $seen): void {
            $this->guard->lockTarget($person, $person->names()->getRelated());
            $existing = $person->names()->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach (array_keys($seen) as $id) {
                if (! $existing->has($id)) {
                    throw new InvalidArgumentException('The selected name does not belong to this person.');
                }
            }

            foreach ($rows as $row) {
                $attributes = [
                    ...$row->attributes(),
                    'language_code' => $row->languageCode ?? $locale,
                    'is_primary' => $row->isPrimary ?? false,
                ];

                $name = $row->id === null ? null : $existing->get($row->id);

                if ($name instanceof PersonName) {
                    $this->writer->update($person, $name, $attributes);
                } else {
                    $this->writer->create($person, $attributes);
                }
            }

            foreach ($existing as $name) {
                if (! isset($seen[$name->id])) {
                    $this->writer->delete($person, $name);
                }
            }
        });
    }

    public function save(Person $person, PersonNameData $row, string $locale): PersonName
    {
        $locale = $this->locale($locale);

        return $person->getConnection()->transaction(function () use ($person, $row, $locale): PersonName {
            $this->guard->lockTarget($person, $person->names()->getRelated());

            if ($row->id !== null) {
                $name = $person->names()->whereKey($row->id)->lockForUpdate()->firstOrFail();

                return $this->writer->update($person, $name, $row->attributes());
            }

            if ($row->nameType === null || $row->fullName === null) {
                throw new InvalidArgumentException('New names require a name type and full name.');
            }

            return $this->writer->create($person, [
                ...$row->attributes(),
                'language_code' => $row->languageCode ?? $locale,
                'is_primary' => $row->isPrimary ?? false,
            ]);
        });
    }

    /** @param list<string> $nameIds */
    public function delete(Person $person, array $nameIds): int
    {
        $nameIds = array_values(array_unique(array_filter($nameIds, Str::isUuid(...))));

        if ($nameIds === []) {
            return 0;
        }

        return $person->getConnection()->transaction(function () use ($person, $nameIds): int {
            $this->guard->lockTarget($person, $person->names()->getRelated());
            $count = 0;

            foreach (array_chunk($nameIds, 100) as $batch) {
                foreach ($person->names()->whereKey($batch)->orderBy('id')->lockForUpdate()->get() as $name) {
                    $this->writer->delete($person, $name);
                    $count++;
                }
            }

            return $count;
        });
    }

    private function locale(string $locale): string
    {
        $locale = mb_strtolower(mb_trim($locale));

        if ($locale === '' || mb_strlen($locale) > 10) {
            throw new InvalidArgumentException('An explicit valid default language code is required.');
        }

        return $locale;
    }
}
