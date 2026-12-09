<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Forms\Queries;

use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Data\FeedbackFormData;
use AIArmada\Feedback\Data\FeedbackQuestionData;
use AIArmada\Feedback\Data\FeedbackSectionData;
use AIArmada\Feedback\Features\Forms\Actions\ArchiveFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Actions\CloseFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormFromTemplateAction;
use AIArmada\Feedback\Features\Forms\Actions\DeleteFeedbackQuestionAction;
use AIArmada\Feedback\Features\Forms\Actions\DeleteFeedbackSectionAction;
use AIArmada\Feedback\Features\Forms\Actions\PublishFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Actions\SaveFeedbackFormStructureAction;
use AIArmada\Feedback\Features\Forms\Actions\UpdateFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use AIArmada\Feedback\Features\Forms\Models\FeedbackForm;
use AIArmada\Feedback\Features\Forms\Models\FeedbackQuestion;
use AIArmada\Feedback\Features\Forms\Models\FeedbackSection;
use AIArmada\Feedback\Features\Forms\Models\FeedbackTemplate;

final readonly class EloquentFormsApi implements FormsApi
{
    public function __construct(
        private CreateFeedbackFormAction $createForm,
        private UpdateFeedbackFormAction $updateForm,
        private PublishFeedbackFormAction $publishForm,
        private CloseFeedbackFormAction $closeForm,
        private ArchiveFeedbackFormAction $archiveForm,
        private CreateFeedbackFormFromTemplateAction $createFormFromTemplate,
        private SaveFeedbackFormStructureAction $saveStructure,
        private DeleteFeedbackSectionAction $deleteSection,
        private DeleteFeedbackQuestionAction $deleteQuestion,
    ) {}

    public function formModelClass(): string
    {
        return FeedbackForm::class;
    }

    public function templateModelClass(): string
    {
        return FeedbackTemplate::class;
    }

    public function sectionModelClass(): string
    {
        return FeedbackSection::class;
    }

    public function questionModelClass(): string
    {
        return FeedbackQuestion::class;
    }

    public function createForm(CreateFeedbackFormData $data): FeedbackFormData
    {
        return $this->formData($this->createForm->execute($data));
    }

    public function updateForm(string $formId, array $attributes): FeedbackFormData
    {
        return $this->formData($this->updateForm->execute($this->form($formId), $attributes));
    }

    public function publishForm(string $formId): FeedbackFormData
    {
        return $this->formData($this->publishForm->execute($this->form($formId)));
    }

    public function closeForm(string $formId): FeedbackFormData
    {
        return $this->formData($this->closeForm->execute($this->form($formId)));
    }

    public function archiveForm(string $formId): FeedbackFormData
    {
        return $this->formData($this->archiveForm->execute($this->form($formId)));
    }

    public function createFormFromTemplate(string $templateId): FeedbackFormData
    {
        return $this->formData($this->createFormFromTemplate->execute($this->template($templateId)));
    }

    public function saveSection(string $formId, array $attributes, ?string $sectionId = null): FeedbackSectionData
    {
        return $this->sectionData($this->saveStructure->saveSection(
            $formId,
            $attributes,
            $sectionId !== null ? $this->section($sectionId) : null,
        ));
    }

    public function deleteSection(string $sectionId): void
    {
        $this->deleteSection->execute($this->section($sectionId));
    }

    public function saveQuestion(string $formId, array $attributes, ?string $questionId = null): FeedbackQuestionData
    {
        return $this->questionData($this->saveStructure->saveQuestion(
            $formId,
            $attributes,
            $questionId !== null ? $this->question($questionId) : null,
        ));
    }

    public function deleteQuestion(string $questionId): void
    {
        $this->deleteQuestion->execute($this->question($questionId));
    }

    public function sectionOptions(string $formId): array
    {
        return $this->form($formId)->sections()
            ->orderBy('order_column')
            ->pluck('title', 'id')
            ->all();
    }

    public function formStructureCounts(string $formId): array
    {
        $form = $this->form($formId);

        return [
            'sections' => $form->sections()->count(),
            'questions' => $form->questions()->count(),
        ];
    }

    private function form(string $formId): FeedbackForm
    {
        return FeedbackForm::query()->findOrFail($formId);
    }

    private function template(string $templateId): FeedbackTemplate
    {
        return FeedbackTemplate::query()->findOrFail($templateId);
    }

    private function section(string $sectionId): FeedbackSection
    {
        return FeedbackSection::query()->findOrFail($sectionId);
    }

    private function question(string $questionId): FeedbackQuestion
    {
        return FeedbackQuestion::query()->findOrFail($questionId);
    }

    private function formData(FeedbackForm $form): FeedbackFormData
    {
        return new FeedbackFormData(
            id: $form->id,
            name: $form->name,
            slug: $form->slug,
            purpose: $form->purpose,
            status: $form->status->value,
            visibility: $form->visibility->value,
        );
    }

    private function sectionData(FeedbackSection $section): FeedbackSectionData
    {
        return new FeedbackSectionData(
            id: $section->id,
            feedback_form_id: $section->feedback_form_id,
            key: $section->key,
            title: $section->title,
            order_column: $section->order_column,
        );
    }

    private function questionData(FeedbackQuestion $question): FeedbackQuestionData
    {
        return new FeedbackQuestionData(
            id: $question->id,
            feedback_form_id: $question->feedback_form_id,
            feedback_section_id: $question->feedback_section_id,
            key: $question->key,
            type: $question->type,
            label: $question->label,
        );
    }
}
