<?php

declare(strict_types=1);

use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Data\SubmittedAnswerData;

it('accepts a list of submitted answers', function (): void {
    $answer = new SubmittedAnswerData(questionId: 'q1', questionKey: 'k1', value: 'v1');

    $data = new SubmitFeedbackResponseData(formId: 'form-1', answers: [$answer]);

    expect($data->answers)->toBe([$answer]);
});

it('rejects non-answer values at the construction boundary', function (): void {
    new SubmitFeedbackResponseData(formId: 'form-1', answers: ['not-an-answer']);
})->throws(InvalidArgumentException::class);

it('rejects non-list answers at the construction boundary', function (): void {
    $answer = new SubmittedAnswerData(questionId: 'q1', questionKey: 'k1', value: 'v1');

    new SubmitFeedbackResponseData(formId: 'form-1', answers: ['first' => $answer]);
})->throws(InvalidArgumentException::class);
