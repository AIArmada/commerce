<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Titles\Api;

use AIArmada\Persons\Data\TitleAssignmentData;
use AIArmada\Persons\Data\TitleData;
use AIArmada\Persons\Data\TitleIssuerData;

interface TitlesApi
{
    public function titleModelClass(): string;

    public function titleIssuerModelClass(): string;

    /** @param array<string, mixed> $attributes */
    public function createTitle(array $attributes): TitleData;

    /** @param array<string, mixed> $attributes */
    public function updateTitle(string $titleId, array $attributes): TitleData;

    public function deleteTitle(string $titleId): bool;

    public function titlePositionOccupied(string $categoryId, string $usagePosition, int $position): bool;

    /** @param array<string, mixed> $attributes */
    public function createTitleIssuer(array $attributes): TitleIssuerData;

    /** @param array<string, mixed> $attributes */
    public function updateTitleIssuer(string $issuerId, array $attributes): TitleIssuerData;

    public function deleteTitleIssuer(string $issuerId): bool;

    /** @param array<string, mixed> $attributes */
    public function assignTitle(string $personId, string $titleId, array $attributes = []): TitleAssignmentData;

    /** @param array<string, mixed> $attributes */
    public function updateTitleAssignment(string $personId, string $assignmentId, array $attributes): TitleAssignmentData;

    public function deleteTitleAssignment(string $personId, string $assignmentId): bool;

    public function assertTitleExists(string $titleId): void;

    public function personHasTitleAssignment(string $personId, string $titleId, ?string $excludeAssignmentId = null): bool;
}
