<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Actions;

use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Feedback\Features\Forms\Api\ReadsOwnedFormIdentity;
use AIArmada\Feedback\Features\Responses\Models\FeedbackAnswer;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Feedback\Support\ScoreCalculator;
use RuntimeException;

final class CalculateFeedbackResponseScoreAction
{
    public function __construct(
        private readonly ScoreCalculator $scores,
        private readonly ReadsOwnedFormIdentity $forms,
    ) {}

    public function execute(FeedbackResponse $response): FeedbackResponse
    {
        return $response->getConnection()->transaction(function () use ($response): FeedbackResponse {
            if (FeedbackResponse::ownerScopeConfig()->enabled) {
                OwnerWriteGuard::findOrFailForOwner(FeedbackResponse::class, $response->id);
            }

            $response = FeedbackResponse::query()->whereKey($response->id)->lockForUpdate()->firstOrFail();

            $answers = FeedbackAnswer::query()
                ->where('feedback_response_id', $response->id)
                ->whereNotNull('score')
                ->get();

            $questions = $this->forms->questionDefinitions(
                $response->feedback_form_id,
                array_values($answers->map(static fn (FeedbackAnswer $answer): string => $answer->feedback_question_id)->unique()->all()),
            );
            $totalScore = 0.0;
            $maxScore = 0.0;
            $seenQuestions = [];

            foreach ($answers as $answer) {
                $question = $questions[$answer->feedback_question_id] ?? null;

                if ($question === null || isset($seenQuestions[$question->id])) {
                    continue;
                }

                $seenQuestions[$question->id] = true;
                $totalScore += (float) $answer->score;
                $maxScore += $this->scores->calculateMaxScore($question) ?? 0.0;
            }

            if (! $response->forceFill([
                'score' => $totalScore,
                'max_score' => $maxScore,
            ])->save()) {
                throw new RuntimeException('Feedback response scoring was cancelled.');
            }

            return $response;
        });
    }
}
