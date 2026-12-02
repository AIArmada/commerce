<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Forms\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Feedback\Features\Forms\Models\FeedbackForm;
use AIArmada\Feedback\Features\Forms\Models\FeedbackQuestion;
use RuntimeException;

final readonly class DeleteFeedbackQuestionAction
{
    public function execute(FeedbackQuestion $question): void
    {
        $question->getConnection()->transaction(function () use ($question): void {
            if (FeedbackQuestion::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(FeedbackQuestion::class, $question->id);
            }

            $question = FeedbackQuestion::query()->whereKey($question->id)->firstOrFail();
            FeedbackForm::query()->whereKey($question->feedback_form_id)->lockForUpdate()->firstOrFail();
            if (! FeedbackQuestion::query()->whereKey($question->id)->lockForUpdate()->firstOrFail()->delete()) {
                throw new RuntimeException('Feedback question deletion was cancelled.');
            }
        });
    }
}
