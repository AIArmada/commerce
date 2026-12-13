<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Actions;

use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Feedback\Exceptions\FeedbackInvitationExpiredException;
use AIArmada\Feedback\Features\Forms\Api\ReadsSubmissionForm;
use AIArmada\Feedback\Features\Forms\Api\SubmissionFormDefinition;
use AIArmada\Feedback\Features\Invitations\Api\ManagesInvitationLifecycle;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use AIArmada\Feedback\Features\Testimonials\Api\ExtractsTestimonials;
use AIArmada\Feedback\Support\FeedbackModelReferenceGuard;
use AIArmada\Feedback\Support\FeedbackSubmissionGuard;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use RuntimeException;
use Throwable;

final class SubmitFeedbackResponseAction
{
    public function __construct(
        private readonly StartFeedbackResponseAction $startResponse,
        private readonly ValidateFeedbackAnswersAction $validateAnswers,
        private readonly NormalizeFeedbackAnswerAction $normalizeAnswer,
        private readonly CalculateFeedbackAnswerScoreAction $calculateAnswerScore,
        private readonly CalculateFeedbackResponseScoreAction $calculateResponseScore,
        private readonly ExtractsTestimonials $extractTestimonial,
        private readonly FeedbackSubmissionGuard $submissionGuard,
        private readonly ReadsSubmissionForm $forms,
        private readonly FeedbackModelReferenceGuard $referenceGuard,
        private readonly ManagesInvitationLifecycle $invitationLifecycle,
    ) {}

    public function execute(SubmitFeedbackResponseData $data): FeedbackResponse
    {
        try {
            return retry(
                5,
                fn (): FeedbackResponse => $this->executeWithinTransaction($data),
                50,
                fn (Throwable $exception): bool => $exception instanceof DeadlockException,
            );
        } catch (FeedbackInvitationExpiredException $exception) {
            $this->invitationLifecycle->expire($exception->invitationId);

            throw $exception;
        }
    }

    private function executeWithinTransaction(SubmitFeedbackResponseData $data): FeedbackResponse
    {
        return (new FeedbackResponse)->getConnection()->transaction(function () use ($data): FeedbackResponse {
            $form = $this->forms->requireOwned($data->formId);

            $this->submissionGuard->assertFormAcceptingSubmissions(
                $form,
                $data->isAnonymous,
                $data->respondentType,
                $data->respondentId,
            );
            $this->assertSubmittedQuestionsBelongToForm($form, $data);

            $respondent = $this->referenceGuard->resolveRespondent($data->respondentType, $data->respondentId);
            $respondentType = $respondent?->getMorphClass();
            $respondentId = $respondent === null ? null : (string) $respondent->getKey();
            if ($data->invitationId !== null) {
                $this->invitationLifecycle->assertUsable($data->invitationId, $form->id, $respondentType, $respondentId);
            }

            $existingResponse = $this->findExistingSubmittedResponse($form, $respondentType, $respondentId);

            if ($existingResponse !== null) {
                return $existingResponse;
            }

            try {
                return (new FeedbackResponse)->getConnection()->transaction(function () use ($form, $data, $respondentType, $respondentId): FeedbackResponse {
                    $response = $this->startResponse->execute(
                        formId: $form->id,
                        respondentType: $respondentType,
                        respondentId: $respondentId,
                        invitationId: $data->invitationId,
                        isAnonymous: $data->isAnonymous,
                        metadata: $data->metadata,
                    );

                    $submittedValues = [];
                    foreach ($data->answers as $answer) {
                        $submittedValues[$answer->questionKey] = $answer->value;
                    }

                    $visibleQuestions = $this->validateAnswers->execute($form->questions, $submittedValues);

                    foreach ($visibleQuestions as $question) {
                        $value = $submittedValues[$question->key] ?? null;

                        if ($value === null && ! $question->isRequired) {
                            continue;
                        }

                        $normalized = $this->normalizeAnswer->execute($question, $value);
                        $score = $this->calculateAnswerScore->execute($question, $value);

                        $answerData = array_merge($normalized, [
                            'feedback_response_id' => $response->id,
                            'feedback_question_id' => $question->id,
                            'score' => $score,
                        ]);

                        $answer = $response->answers()->make($answerData);

                        if (! $answer->save()) {
                            throw new RuntimeException('Feedback answer creation was cancelled.');
                        }
                    }

                    if (! $response->forceFill([
                        'status' => FeedbackResponseStatus::Submitted,
                        'is_anonymous' => $data->isAnonymous,
                        'enforce_respondent_uniqueness' => $form->isOneResponsePerRespondent,
                        'submitted_at' => CarbonImmutable::now(),
                        'ip_address' => $data->ipAddress !== null
                            ? mb_substr($data->ipAddress, 0, 255)
                            : null,
                        'user_agent' => $data->userAgent,
                        'metadata' => $data->metadata,
                    ])->save()) {
                        throw new RuntimeException('Feedback response submission was cancelled.');
                    }

                    if ($data->invitationId !== null) {
                        $this->invitationLifecycle->submit($data->invitationId);
                    }

                    $response = $this->calculateResponseScore->execute($response);

                    if (config('feedback.features.testimonials', true)) {
                        $this->extractTestimonial->execute($response->id);
                    }

                    FeedbackResponseSubmitted::dispatch($response->id, $response->feedback_form_id, $response->owner_type, $response->owner_id, $response->submitted_at ?? throw new RuntimeException('Submitted feedback requires a timestamp.'));

                    return $response;
                }, 5);
            } catch (QueryException $exception) {
                if (! $this->isDuplicateResponseConstraintViolation($exception)) {
                    throw $exception;
                }

                $existingResponse = $this->findExistingSubmittedResponse($form, $respondentType, $respondentId);

                if ($existingResponse === null) {
                    throw $exception;
                }

                return $existingResponse;
            }
        }, 5);
    }

    private function findExistingSubmittedResponse(
        SubmissionFormDefinition $form,
        ?string $respondentType,
        ?string $respondentId,
    ): ?FeedbackResponse {
        if (! $form->isOneResponsePerRespondent
            || $respondentType === null
            || $respondentId === null) {
            return null;
        }

        return FeedbackResponse::query()
            ->lockForUpdate()
            ->where('feedback_form_id', $form->id)
            ->where('respondent_type', $respondentType)
            ->where('respondent_id', $respondentId)
            ->whereIn('status', [FeedbackResponseStatus::Submitted, FeedbackResponseStatus::Reviewed])
            ->first();
    }

    private function isDuplicateResponseConstraintViolation(QueryException $exception): bool
    {
        return (string) ($exception->errorInfo[0] ?? $exception->getPrevious()?->getCode() ?? $exception->getCode()) === '23505';
    }

    private function assertSubmittedQuestionsBelongToForm(
        SubmissionFormDefinition $form,
        SubmitFeedbackResponseData $data,
    ): void {
        $questions = array_column($form->questions, null, 'id');
        $seenQuestionIds = [];
        $seenQuestionKeys = [];

        foreach ($data->answers as $answer) {
            $question = $questions[$answer->questionId] ?? null;

            if ($question === null || $question->key !== $answer->questionKey) {
                throw new RuntimeException('A submitted answer references a question outside the selected form.');
            }

            if (isset($seenQuestionIds[$answer->questionId]) || isset($seenQuestionKeys[$answer->questionKey])) {
                throw new RuntimeException('A question may only be answered once per response.');
            }

            $seenQuestionIds[$answer->questionId] = true;
            $seenQuestionKeys[$answer->questionKey] = true;
        }
    }
}
