<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Queries;

use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Features\Responses\Api\ReadsSubjectFeedbackMetrics;
use AIArmada\Feedback\Features\Responses\Models\FeedbackAnswer;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use Illuminate\Database\Eloquent\Builder;

final readonly class ReadSubjectFeedbackMetricsQuery implements ReadsSubjectFeedbackMetrics
{
    public function __construct(private NpsCalculator $calculator) {}

    public function average(string $subjectType, string $subjectId, ?string $questionKey = null): ?float
    {
        if ($questionKey !== null) {
            $answers = FeedbackAnswer::query()
                ->whereHas('response', function (Builder $query) use ($subjectType, $subjectId): void {
                    $query->where('subject_type', $subjectType)
                        ->where('subject_id', $subjectId)
                        ->whereIn('status', [FeedbackResponseStatus::Submitted, FeedbackResponseStatus::Reviewed]);
                });
            $average = AnswerQuestionFilter::apply($answers, questionKey: $questionKey)
                ->whereNotNull('score')
                ->avg('score');
        } else {
            $average = $this->responses($subjectType, $subjectId)->whereNotNull('score')->avg('score');
        }

        return $average === null ? null : (float) $average;
    }

    public function nps(string $subjectType, string $subjectId, ?string $formId = null): ?int
    {
        return $this->calculator->forSubject($subjectType, $subjectId, $formId)->score;
    }

    /** @return Builder<FeedbackResponse> */
    private function responses(string $subjectType, string $subjectId): Builder
    {
        return FeedbackResponse::query()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->whereIn('status', [FeedbackResponseStatus::Submitted, FeedbackResponseStatus::Reviewed]);
    }
}
