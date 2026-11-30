<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Actions;

use AIArmada\Feedback\Contracts\AnswerNormalizer;
use AIArmada\Feedback\Features\Forms\Api\QuestionDefinition;
use Carbon\CarbonImmutable;

final class NormalizeFeedbackAnswerAction
{
    public function __construct(private readonly AnswerNormalizer $normalizer) {}

    /** @return array{value: mixed, number_value?: float|null, text_value?: mixed, date_value?: string|null, datetime_value?: CarbonImmutable|null, boolean_value?: bool|null} */
    public function execute(QuestionDefinition $question, mixed $value): array
    {
        return $this->normalizer->normalize($question->type, $value);
    }
}
