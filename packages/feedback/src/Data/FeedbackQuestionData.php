<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Data;

use JsonSerializable;

final readonly class FeedbackQuestionData implements JsonSerializable
{
    public function __construct(
        public string $id,
        public string $feedback_form_id,
        public ?string $feedback_section_id,
        public string $key,
        public string $type,
        public string $label,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'feedback_form_id' => $this->feedback_form_id,
            'feedback_section_id' => $this->feedback_section_id,
            'key' => $this->key,
            'type' => $this->type,
            'label' => $this->label,
        ];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
