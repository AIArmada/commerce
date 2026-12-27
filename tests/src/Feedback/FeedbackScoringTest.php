<?php

declare(strict_types=1);

use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Data\SubmittedAnswerData;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Actions\SaveFeedbackFormStructureAction;
use AIArmada\Feedback\Features\Forms\Api\QuestionDefinition;
use AIArmada\Feedback\Features\Responses\Actions\CalculateFeedbackResponseScoreAction;
use AIArmada\Feedback\Features\Responses\Actions\SubmitFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Models\FeedbackAnswer;
use AIArmada\Feedback\Support\ScoreCalculator;

it('submits and scores each supported question type', function (
    string $type,
    mixed $value,
    float $expectedScore,
    array $options = [],
    array $settings = [],
    array $scoringRules = [],
): void {
    $form = app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(
        name: "Scoring {$type}",
        status: 'published',
        visibility: 'public',
    ));
    $structure = app(SaveFeedbackFormStructureAction::class);
    $question = $structure->saveQuestion($form->id, [
        'key' => 'score',
        'type' => $type,
        'label' => 'Score',
        'is_required' => true,
        'is_scored' => true,
        'settings' => $settings,
        'scoring_rules' => $scoringRules,
    ]);

    foreach ($options as $option) {
        $structure->saveOption($question->id, $option);
    }

    $response = app(SubmitFeedbackResponseAction::class)->execute(new SubmitFeedbackResponseData(
        formId: $form->id,
        answers: [
            new SubmittedAnswerData($question->id, $question->key, $value),
        ],
        isAnonymous: true,
    ));

    expect((float) $response->score)->toBe($expectedScore)
        ->and((float) $response->fresh()->score)->toBe($expectedScore);
})->with([
    'short text map' => [
        'short_text', 'excellent', 5.0, [], [], ['map' => ['excellent' => 5]],
    ],
    'single choice' => [
        'single_choice', 'excellent', 5.0,
        [['label' => 'Excellent', 'value' => 'excellent', 'score' => 5]],
    ],
    'multiple choice' => [
        'multiple_choice', ['speed', 'quality'], 7.0,
        [
            ['label' => 'Speed', 'value' => 'speed', 'score' => 3],
            ['label' => 'Quality', 'value' => 'quality', 'score' => 4],
        ],
    ],
    'dropdown' => [
        'dropdown', 'good', 4.0, [['label' => 'Good', 'value' => 'good', 'score' => 4]],
    ],
    'rating' => ['rating', 5, 5.0, [], ['min' => 1, 'max' => 5]],
    'star rating' => ['star_rating', 4, 4.0, [], ['min' => 1, 'max' => 5]],
    'scale' => ['scale', 3, 3.0, [], ['min' => 1, 'max' => 5]],
    'nps' => ['nps', 9, 9.0],
    'csat' => ['csat', 5, 5.0],
    'yes no' => [
        'yes_no', true, 2.0,
        [
            ['label' => 'Yes', 'value' => '1', 'score' => 2],
            ['label' => 'No', 'value' => '0', 'score' => 0],
        ],
    ],
    'boolean' => [
        'boolean', true, 2.0,
        [
            ['label' => 'Yes', 'value' => '1', 'score' => 2],
            ['label' => 'No', 'value' => '0', 'score' => 1],
        ],
    ],
    'matrix' => [
        'matrix', 'good', 3.0, [['label' => 'Good', 'value' => 'good', 'score' => 3]],
    ],
    'likert' => [
        'likert', 'agree', 4.0, [['label' => 'Agree', 'value' => 'agree', 'score' => 4]],
    ],
    'ranking' => [
        'ranking', ['first', 'second'], 5.0,
        [
            ['label' => 'First', 'value' => 'first', 'score' => 3],
            ['label' => 'Second', 'value' => 'second', 'score' => 2],
        ],
    ],
]);

it('calculates max scores for map-scored and multi-select questions', function (): void {
    $calculator = app(ScoreCalculator::class);

    $mapped = new QuestionDefinition(
        id: 'mapped',
        key: 'mapped',
        type: 'short_text',
        isRequired: true,
        isScored: true,
        scoringRules: ['map' => ['yes' => 5, 'no' => 0]],
    );
    $multiSelect = new QuestionDefinition(
        id: 'multi',
        key: 'multi',
        type: 'multiple_choice',
        isRequired: true,
        isScored: true,
        options: [
            ['value' => 'a', 'score' => 3.0],
            ['value' => 'b', 'score' => 4.0],
            ['value' => 'c', 'score' => 0.0],
        ],
    );

    expect($calculator->calculateMaxScore($mapped))->toBe(5.0)
        ->and($calculator->calculateMaxScore($multiSelect))->toBe(7.0);
});

it('excludes scores from answers referencing questions outside the response form', function (): void {
    $create = app(CreateFeedbackFormAction::class);
    $structure = app(SaveFeedbackFormStructureAction::class);
    $form = $create->execute(new CreateFeedbackFormData(name: 'Score Scope', status: 'published', visibility: 'public'));
    $other = $create->execute(new CreateFeedbackFormData(name: 'Other Score Form'));
    $question = $structure->saveQuestion($form->id, [
        'key' => 'nps',
        'type' => 'nps',
        'label' => 'NPS',
        'is_scored' => true,
    ]);
    $foreign = $structure->saveQuestion($other->id, [
        'key' => 'foreign',
        'type' => 'nps',
        'label' => 'Foreign NPS',
        'is_scored' => true,
    ]);
    $response = app(SubmitFeedbackResponseAction::class)->execute(new SubmitFeedbackResponseData(
        formId: $form->id,
        answers: [new SubmittedAnswerData($question->id, $question->key, 8)],
        isAnonymous: true,
    ));
    FeedbackAnswer::query()->create([
        'feedback_response_id' => $response->id,
        'feedback_question_id' => $foreign->id,
        'score' => 100,
    ]);

    $recalculated = app(CalculateFeedbackResponseScoreAction::class)->execute($response);

    expect((float) $recalculated->score)->toBe(8.0)
        ->and((float) $recalculated->fresh()->score)->toBe(8.0);
});
