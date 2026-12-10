<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Identity\Actions;

use AIArmada\Persons\Enums\PersonNameType;
use AIArmada\Persons\Features\Identity\Data\PersonNameData;
use AIArmada\Persons\Features\Identity\Models\PersonName;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\PersonsModelReferenceGuard;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;
use RuntimeException;

final readonly class SavePersonName
{
    public function __construct(
        private PersistPerson $personPersistence,
        private PersonsModelReferenceGuard $references,
    ) {}

    /** @param array<string, mixed> $attributes */
    public function create(Person $person, array $attributes): PersonName
    {
        return $person->getConnection()->transaction(function () use ($person, $attributes): PersonName {
            $locked = $this->lockPerson($person);
            $name = new PersonName($this->attributes($attributes));
            $name->person_id = $locked->getKey();
            $this->persist($locked, $name);
            $locked->unsetRelation('names');
            $this->personPersistence->execute($locked);

            return $name;
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(Person $person, PersonName $name, array $attributes): PersonName
    {
        return $person->getConnection()->transaction(function () use ($person, $name, $attributes): PersonName {
            $locked = $this->lockPerson($person);
            $record = $this->lockName($locked, $name);
            $record->fill($this->attributes($attributes));
            $this->persist($locked, $record);
            $locked->unsetRelation('names');
            $this->personPersistence->execute($locked);

            return $record;
        });
    }

    public function delete(Person $person, PersonName $name): bool
    {
        return $person->getConnection()->transaction(function () use ($person, $name): bool {
            $locked = $this->lockPerson($person);
            $record = $this->lockName($locked, $name);
            if (! $record->delete()) {
                throw new RuntimeException('Person name deletion was cancelled.');
            }
            $locked->unsetRelation('names');
            $this->personPersistence->execute($locked);

            return true;
        });
    }

    /** @param list<PersonNameData> $rows */
    public function replace(Person $person, array $rows, string $locale): void
    {
        $locale = mb_strtolower(mb_trim($locale));
        if ($locale === '' || mb_strlen($locale) > 10) {
            throw new InvalidArgumentException('An explicit valid default language code is required.');
        }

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
            $locked = $this->references->lockTarget($person, $person->names()->getRelated());
            if (! $locked instanceof Person) {
                throw new RuntimeException('Person lock returned an invalid model.');
            }

            $existing = PersonName::query()->where('person_id', $locked->getKey())->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach (array_keys($seen) as $id) {
                if (! $existing->has($id)) {
                    throw new InvalidArgumentException('The selected name does not belong to this person.');
                }
            }

            if ($rows === [] && $existing->isEmpty()) {
                return;
            }

            foreach ($rows as $row) {
                $attributes = [
                    ...$row->attributes(),
                    'language_code' => $row->languageCode ?? $locale,
                    'is_primary' => $row->isPrimary ?? false,
                ];
                $name = $row->id === null ? null : $existing->get($row->id);

                if ($name instanceof PersonName) {
                    $name = $this->lockName($locked, $name);
                    $name->fill($this->attributes($attributes));
                } else {
                    $name = new PersonName($this->attributes($attributes));
                    $name->person_id = $locked->getKey();
                }

                $this->persist($locked, $name);
            }

            foreach ($existing as $name) {
                if (! isset($seen[$name->getKey()]) && ! $this->lockName($locked, $name)->delete()) {
                    throw new RuntimeException('Person name deletion was cancelled.');
                }
            }

            $locked->unsetRelation('names');
            $this->personPersistence->execute($locked);
        });
    }

    private function persist(Person $person, PersonName $name): void
    {
        $name->full_name = mb_trim((string) $name->full_name);
        $name->language_code = mb_strtolower(mb_trim((string) $name->language_code));

        if ($name->full_name === '' || $name->language_code === '' || ! $name->name_type instanceof PersonNameType) {
            throw new InvalidArgumentException('A name, language code and valid name type are required.');
        }

        if ($name->is_primary) {
            $siblings = PersonName::query()
                ->where('person_id', $person->getKey())
                ->where('name_type', $name->name_type->value)
                ->where('language_code', $name->language_code)
                ->where('is_primary', true);

            if ($name->exists) {
                $siblings->whereKeyNot($name->getKey());
            }

            $siblings->update(['is_primary' => false]);
        }

        if (! $name->save()) {
            throw new RuntimeException('Person name persistence was cancelled.');
        }
    }

    private function lockPerson(Person $person): Person
    {
        if (! $person->exists || $person->getKey() === null) {
            throw new InvalidArgumentException('Person must be persisted.');
        }

        return $person->newQuery()->whereKey($person->getKey())->lockForUpdate()->firstOrFail();
    }

    private function lockName(Person $person, PersonName $name): PersonName
    {
        $record = PersonName::query()
            ->where('person_id', $person->getKey())
            ->whereKey($name->getKey())
            ->lockForUpdate()
            ->first();

        if ($record === null) {
            throw new AuthorizationException('The name does not belong to this person.');
        }

        return $record;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function attributes(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(['name_type', 'full_name', 'language_code', 'is_primary']));
    }
}
