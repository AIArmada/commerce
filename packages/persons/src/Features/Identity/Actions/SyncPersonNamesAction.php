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
        $this->writer->replace($person, $rows, $locale);
    }

    public function save(Person $person, PersonNameData $row, string $locale): PersonName
    {
        $locale = $this->locale($locale);

        return $person->getConnection()->transaction(function () use ($person, $row, $locale): PersonName {
            $this->guard->lockTarget($person, $person->names()->getRelated());

            if ($row->id !== null) {
                $name = PersonName::query()
                    ->where('person_id', $person->getKey())
                    ->whereKey($row->id)
                    ->lockForUpdate()
                    ->firstOrFail();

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
                foreach (PersonName::query()->where('person_id', $person->getKey())->whereKey($batch)->orderBy('id')->lockForUpdate()->get() as $name) {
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
