<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Forms\Api;

use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Data\FeedbackFormData;
use AIArmada\Feedback\Data\FeedbackQuestionData;
use AIArmada\Feedback\Data\FeedbackSectionData;

interface FormsApi
{
    public function formModelClass(): string;

    public function templateModelClass(): string;

    public function sectionModelClass(): string;

    public function questionModelClass(): string;

    public function createForm(CreateFeedbackFormData $data): FeedbackFormData;

    /** @param array<string, mixed> $attributes */
    public function updateForm(string $formId, array $attributes): FeedbackFormData;

    public function publishForm(string $formId): FeedbackFormData;

    public function closeForm(string $formId): FeedbackFormData;

    public function archiveForm(string $formId): FeedbackFormData;

    public function createFormFromTemplate(string $templateId): FeedbackFormData;

    /** @param array<string, mixed> $attributes */
    public function saveSection(string $formId, array $attributes, ?string $sectionId = null): FeedbackSectionData;

    public function deleteSection(string $sectionId): void;

    /** @param array<string, mixed> $attributes */
    public function saveQuestion(string $formId, array $attributes, ?string $questionId = null): FeedbackQuestionData;

    public function deleteQuestion(string $questionId): void;

    /** @return array<string, string> */
    public function sectionOptions(string $formId): array;

    /** @return array{sections: int, questions: int} */
    public function formStructureCounts(string $formId): array;
}
