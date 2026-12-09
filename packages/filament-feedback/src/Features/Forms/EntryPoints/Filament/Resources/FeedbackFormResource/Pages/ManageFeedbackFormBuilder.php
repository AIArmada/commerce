<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\Feedback\Features\Forms\Api\FormsApi;
use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Model;

final class ManageFeedbackFormBuilder extends Page
{
    use InteractsWithRecord;
    use VerifiesRecordOwnerContext;

    protected static string $resource = FeedbackFormResource::class;

    public function mount(int | string $record): void
    {
        $this->record = $this->resolveRecord($record);

        $this->authorizeAccess();
    }

    protected function authorizeAccess(): void
    {
        abort_unless(static::getResource()::canEdit($this->getRecord()), 403);
    }

    protected function failOwnerGuard(): void
    {
        abort(403);
    }

    public function getView(): string
    {
        return 'filament-feedback::pages.feedback-form-builder';
    }

    /**
     * @return array{sections: int, questions: int, edit_url: string}
     */
    public function getBuilderSummary(): array
    {
        $form = $this->getForm();
        $counts = app(FormsApi::class)->formStructureCounts((string) $form->getKey());

        return [
            'sections' => $counts['sections'],
            'questions' => $counts['questions'],
            'edit_url' => static::getResource()::getUrl('edit', ['record' => $form]),
        ];
    }

    private function getForm(): Model
    {
        $record = $this->getRecord();
        $modelClass = static::getResource()::getModel();

        abort_unless($record instanceof $modelClass, 404);

        return $record;
    }
}
