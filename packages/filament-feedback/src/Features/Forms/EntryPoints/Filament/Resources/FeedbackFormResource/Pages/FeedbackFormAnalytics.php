<?php

declare(strict_types=1);

namespace AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource\Pages;

use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\Feedback\Data\FeedbackAnalyticsData;
use AIArmada\Feedback\Features\Analytics\Api\AnalyticsApi;
use AIArmada\FilamentFeedback\Features\Forms\EntryPoints\Filament\Resources\FeedbackFormResource;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Illuminate\Database\Eloquent\Model;

final class FeedbackFormAnalytics extends Page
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
        abort_unless(static::getResource()::canView($this->getRecord()), 403);
    }

    protected function failOwnerGuard(): void
    {
        abort(403);
    }

    public function getView(): string
    {
        return 'filament-feedback::pages.feedback-form-analytics';
    }

    public function getAnalytics(): FeedbackAnalyticsData
    {
        return app(AnalyticsApi::class)->summaryForForm((string) $this->getForm()->getKey());
    }

    /**
     * @return list<array{id: string, text_value: string}>
     */
    public function getLatestComments(): array
    {
        return app(AnalyticsApi::class)->latestComments((string) $this->getForm()->getKey());
    }

    private function getForm(): Model
    {
        $record = $this->getRecord();
        $modelClass = static::getResource()::getModel();

        abort_unless($record instanceof $modelClass, 404);

        return $record;
    }
}
