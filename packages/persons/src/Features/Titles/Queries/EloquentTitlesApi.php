<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Queries;

use AIArmada\Persons\Data\TitleAssignmentData;
use AIArmada\Persons\Data\TitleData;
use AIArmada\Persons\Data\TitleIssuerData;
use AIArmada\Persons\Features\Titles\Actions\AssignTitleAction;
use AIArmada\Persons\Features\Titles\Actions\DeleteTitle;
use AIArmada\Persons\Features\Titles\Actions\DeleteTitleIssuer;
use AIArmada\Persons\Features\Titles\Actions\ReorderTitleAction;
use AIArmada\Persons\Features\Titles\Actions\SaveTitleIssuer;
use AIArmada\Persons\Features\Titles\Api\TitlesApi;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleIssuer;
use AIArmada\Persons\Models\Person;
use AIArmada\Persons\Support\ModelResolver;

final readonly class EloquentTitlesApi implements TitlesApi
{
    public function __construct(
        private ReorderTitleAction $titles,
        private DeleteTitle $deleteTitle,
        private SaveTitleIssuer $issuers,
        private DeleteTitleIssuer $deleteIssuer,
        private AssignTitleAction $assignments,
        private TitleDataMapper $mapper,
    ) {}

    public function titleModelClass(): string
    {
        return Title::class;
    }

    public function titleIssuerModelClass(): string
    {
        return TitleIssuer::class;
    }

    public function createTitle(array $attributes): TitleData
    {
        return $this->mapper->fromTitle($this->titles->create($attributes));
    }

    public function updateTitle(string $titleId, array $attributes): TitleData
    {
        return $this->mapper->fromTitle($this->titles->update($this->title($titleId), $attributes));
    }

    public function deleteTitle(string $titleId): bool
    {
        return $this->deleteTitle->execute($this->title($titleId));
    }

    public function titlePositionOccupied(string $categoryId, string $usagePosition, int $position): bool
    {
        return Title::query()
            ->where('category_id', $categoryId)
            ->where('usage_position', $usagePosition)
            ->where('sort_order', $position)
            ->exists();
    }

    public function createTitleIssuer(array $attributes): TitleIssuerData
    {
        return $this->mapper->fromTitleIssuer($this->issuers->create($attributes));
    }

    public function updateTitleIssuer(string $issuerId, array $attributes): TitleIssuerData
    {
        return $this->mapper->fromTitleIssuer($this->issuers->update($this->issuer($issuerId), $attributes));
    }

    public function deleteTitleIssuer(string $issuerId): bool
    {
        return $this->deleteIssuer->execute($this->issuer($issuerId));
    }

    public function assignTitle(string $personId, string $titleId, array $attributes = []): TitleAssignmentData
    {
        return $this->mapper->fromTitleAssignment($this->assignments->execute($this->person($personId), $titleId, $attributes));
    }

    public function updateTitleAssignment(string $personId, string $assignmentId, array $attributes): TitleAssignmentData
    {
        return $this->mapper->fromTitleAssignment(
            $this->assignments->update($this->person($personId), $this->assignment($assignmentId), $attributes)
        );
    }

    public function deleteTitleAssignment(string $personId, string $assignmentId): bool
    {
        return $this->assignments->delete($this->person($personId), $this->assignment($assignmentId));
    }

    public function assertTitleExists(string $titleId): void
    {
        Title::query()->findOrFail($titleId);
    }

    public function personHasTitleAssignment(string $personId, string $titleId, ?string $excludeAssignmentId = null): bool
    {
        $person = $this->person($personId);

        return TitleAssignment::query()
            ->where('titleable_type', $person->getMorphClass())
            ->where('titleable_id', $person->getKey())
            ->where('title_id', $titleId)
            ->when($excludeAssignmentId !== null, static fn ($query) => $query->whereKeyNot($excludeAssignmentId))
            ->exists();
    }

    private function title(string $titleId): Title
    {
        return Title::query()->findOrFail($titleId);
    }

    private function issuer(string $issuerId): TitleIssuer
    {
        return TitleIssuer::query()->findOrFail($issuerId);
    }

    private function assignment(string $assignmentId): TitleAssignment
    {
        return TitleAssignment::query()->findOrFail($assignmentId);
    }

    private function person(string $personId): Person
    {
        $class = ModelResolver::personClass();

        return $class::query()->findOrFail($personId);
    }
}
