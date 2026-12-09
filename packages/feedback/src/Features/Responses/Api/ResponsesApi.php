<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Api;

use AIArmada\Feedback\Data\FeedbackResponseData;

interface ResponsesApi
{
    public function responseModelClass(): string;

    public function answerModelClass(): string;

    public function reviewResponse(string $responseId): FeedbackResponseData;

    public function rejectResponse(string $responseId): FeedbackResponseData;

    public function markResponseAsSpam(string $responseId): FeedbackResponseData;
}
