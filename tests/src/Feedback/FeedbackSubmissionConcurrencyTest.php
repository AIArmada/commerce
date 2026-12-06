<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\Commerce\Tests\Support\FreshPostgresSchema;
use AIArmada\Feedback\Data\CreateFeedbackFormData;
use AIArmada\Feedback\Data\SubmitFeedbackResponseData;
use AIArmada\Feedback\Enums\FeedbackResponseStatus;
use AIArmada\Feedback\Events\FeedbackResponseStarted;
use AIArmada\Feedback\Events\FeedbackResponseSubmitted;
use AIArmada\Feedback\Features\Forms\Actions\CreateFeedbackFormAction;
use AIArmada\Feedback\Features\Forms\Models\FeedbackForm;
use AIArmada\Feedback\Features\Responses\Actions\SubmitFeedbackResponseAction;
use AIArmada\Feedback\Features\Responses\Models\FeedbackResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(FreshPostgresSchema::class);

it('returns one submitted response when submissions race', function (): void {
    if (! function_exists('pcntl_fork')) {
        $this->markTestSkipped('The pcntl extension is required for concurrency tests.');
    }

    Event::fake([FeedbackResponseStarted::class, FeedbackResponseSubmitted::class]);
    config()->set('feedback.features.testimonials', false);

    $respondent = User::query()->create([
        'name' => 'Concurrent Respondent',
        'email' => 'concurrent-respondent-' . uniqid() . '@example.com',
        'password' => 'secret',
    ]);
    $form = publishedConcurrentFeedbackForm('Concurrent Form', isOneResponsePerRespondent: true);
    $data = new SubmitFeedbackResponseData(
        formId: $form->id,
        answers: [],
        respondentType: $respondent->getMorphClass(),
        respondentId: (string) $respondent->getKey(),
    );
    feedbackConcurrencyCommitFixtures();

    try {

        $results = feedbackConcurrencyRunParallelAttempts(function () use ($data): array {
            $response = app(SubmitFeedbackResponseAction::class)->execute($data);

            return [
                'response_id' => (string) $response->getKey(),
                'status' => $response->status->value,
            ];
        });
        $successfulResults = array_values(array_filter(
            $results,
            fn (array $result): bool => $result['success'] === true,
        ));

        expect($successfulResults)->toHaveCount(2)
            ->and(array_unique(array_map(
                fn (array $result): string => $result['result']['response_id'],
                $successfulResults,
            )))->toHaveCount(1)
            ->and(FeedbackResponse::query()
                ->where('feedback_form_id', $form->id)
                ->where('respondent_type', $respondent->getMorphClass())
                ->where('respondent_id', $respondent->getKey())
                ->where('status', FeedbackResponseStatus::Submitted)
                ->count())->toBe(1);
    } finally {
        DB::purge('testing');
    }
});

function publishedConcurrentFeedbackForm(
    string $name,
    bool $isOneResponsePerRespondent = false,
): FeedbackForm {
    return app(CreateFeedbackFormAction::class)->execute(new CreateFeedbackFormData(
        name: $name,
        status: 'published',
        visibility: 'public',
        isOneResponsePerRespondent: $isOneResponsePerRespondent,
    ));
}

/**
 * @param  Closure(int): array<string, mixed>  $attempt
 * @return list<array{success: bool, result?: array<string, mixed>, exception?: string, message?: string}>
 */
function feedbackConcurrencyRunParallelAttempts(Closure $attempt): array
{
    $barrierPath = feedbackConcurrencyTemporaryPath('feedback-barrier-');
    $readyPaths = [
        feedbackConcurrencyTemporaryPath('feedback-ready-'),
        feedbackConcurrencyTemporaryPath('feedback-ready-'),
    ];
    $resultPaths = [
        feedbackConcurrencyTemporaryPath('feedback-result-'),
        feedbackConcurrencyTemporaryPath('feedback-result-'),
    ];
    $processIds = [];

    try {
        foreach ([0, 1] as $attemptNumber) {
            $processId = pcntl_fork();

            if ($processId === -1) {
                throw new RuntimeException('Unable to fork a feedback concurrency attempt.');
            }

            if ($processId === 0) {
                file_put_contents($readyPaths[$attemptNumber], 'ready', LOCK_EX);

                try {
                    DB::connection('testing')->statement("SET lock_timeout = '10s'");

                    while (! is_file($barrierPath)) {
                        usleep(1000);
                    }

                    $result = [
                        'success' => true,
                        'result' => $attempt($attemptNumber),
                    ];
                } catch (Throwable $exception) {
                    $result = [
                        'success' => false,
                        'exception' => $exception::class,
                        'message' => $exception->getMessage(),
                    ];
                }

                file_put_contents($resultPaths[$attemptNumber], json_encode($result, JSON_THROW_ON_ERROR), LOCK_EX);

                DB::purge('testing');

                exit(0);
            }

            $processIds[] = $processId;
        }

        $deadline = microtime(true) + 10;

        while (! is_file($readyPaths[0]) || ! is_file($readyPaths[1])) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Feedback concurrency attempts did not reach the barrier.');
            }

            usleep(1000);
        }

        file_put_contents($barrierPath, 'go', LOCK_EX);

        foreach ($processIds as $processId) {
            pcntl_waitpid($processId, $status);
        }

        $results = [];

        foreach ($resultPaths as $resultPath) {
            $json = file_get_contents($resultPath);

            if ($json === false) {
                throw new RuntimeException('A feedback concurrency attempt did not write a result.');
            }

            $result = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($result)) {
                throw new RuntimeException('A feedback concurrency result was not an array.');
            }

            $results[] = $result;
        }

        return $results;
    } finally {
        foreach ($processIds as $processId) {
            $status = 0;
            $state = pcntl_waitpid($processId, $status, WNOHANG);

            if ($state === 0 && function_exists('posix_kill')) {
                posix_kill($processId, SIGTERM);
                pcntl_waitpid($processId, $status);
            }
        }

        foreach ([$barrierPath, ...$readyPaths, ...$resultPaths] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }
}

function feedbackConcurrencyTemporaryPath(string $prefix): string
{
    $path = tempnam(sys_get_temp_dir(), $prefix);

    if ($path === false) {
        throw new RuntimeException('Unable to create a feedback concurrency path.');
    }

    unlink($path);

    return $path;
}

function feedbackConcurrencyCommitFixtures(): void
{
    $connection = DB::connection('testing');

    while ($connection->transactionLevel() > 0) {
        $connection->commit();
    }

    DB::purge('testing');
}
