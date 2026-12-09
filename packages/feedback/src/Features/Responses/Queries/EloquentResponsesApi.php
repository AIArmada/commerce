<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Queries;

use AIArmada\Feedback\Data\FeedbackResponseData;
use AIArmada\Feedback\Features\Responses\Actions\MarkFeedbackResponseAsSpamAction;
use AIArmada\Feedback\Features\Responses\Actions\RejectFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Actions\ReviewFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Api\ResponsesApi;
use AIArmada\Feedback\Features\Responses\Models\FeedbackAnswer;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;

final readonly class EloquentResponsesApi implements ResponsesApi
{
    public function __construct(
        private ReviewFeedbackResponseAction $reviewResponse,
        private RejectFeedbackResponseAction $rejectResponse,
        private MarkFeedbackResponseAsSpamAction $markResponseAsSpam,
    ) {}

    public function responseModelClass(): string
    {
        return FeedbackResponse::class;
    }

    public function answerModelClass(): string
    {
        return FeedbackAnswer::class;
    }

    public function reviewResponse(string $responseId): FeedbackResponseData
    {
        return $this->responseData($this->reviewResponse->execute($this->response($responseId)));
    }

    public function rejectResponse(string $responseId): FeedbackResponseData
    {
        return $this->responseData($this->rejectResponse->execute($this->response($responseId)));
    }

    public function markResponseAsSpam(string $responseId): FeedbackResponseData
    {
        return $this->responseData($this->markResponseAsSpam->execute($this->response($responseId)));
    }

    private function response(string $responseId): FeedbackResponse
    {
        return FeedbackResponse::query()->findOrFail($responseId);
    }

    private function responseData(FeedbackResponse $response): FeedbackResponseData
    {
        return new FeedbackResponseData(
            id: $response->id,
            feedback_form_id: $response->feedback_form_id,
            status: $response->status->value,
        );
    }
}
