<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Forms\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Feedback\Features\Forms\Models\FeedbackQuestion;
use AIArmada\Feedback\Features\Forms\Models\FeedbackSection;

final readonly class DeleteFeedbackSectionDependentsAction
{
    public function execute(FeedbackSection $section): void
    {
        if (FeedbackSection::ownerScopeConfig()->enabled) {
            OwnerWriteGuard::findOrFailForOwner(FeedbackSection::class, $section->id);
        }

        $section->getConnection()->transaction(function () use ($section): void {
            FeedbackQuestion::on($section->getConnectionName())->where('feedback_section_id', $section->id)->update(['feedback_section_id' => null]);
        });
    }
}
