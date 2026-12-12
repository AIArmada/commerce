<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Data;

use InvalidArgumentException;

final readonly class SubmitFeedbackResponseData
{
    /** @var list<SubmittedAnswerData> */
    public array $answers;

    /**
     * @param  array<array-key, mixed>  $answers
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $formId,
        array $answers,
        public ?string $respondentType = null,
        public ?string $respondentId = null,
        public ?string $invitationId = null,
        public bool $isAnonymous = false,
        public ?string $ipAddress = null,
        public ?string $userAgent = null,
        public array $metadata = [],
    ) {
        if (! array_is_list($answers)) {
            throw new InvalidArgumentException('Submitted answers must be a list.');
        }

        $validated = [];

        foreach ($answers as $answer) {
            if (! $answer instanceof SubmittedAnswerData) {
                throw new InvalidArgumentException('Each submitted answer must be a SubmittedAnswerData instance.');
            }

            $validated[] = $answer;
        }

        $this->answers = $validated;
    }
}
