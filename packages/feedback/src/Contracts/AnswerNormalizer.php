<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Contracts;

use Carbon\CarbonImmutable;

interface AnswerNormalizer
{
    /** @return array{value: mixed, number_value?: float|null, text_value?: mixed, date_value?: string|null, datetime_value?: CarbonImmutable|null, boolean_value?: bool|null} */
    public function normalize(string $questionType, mixed $value): array;
}
