<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Analytics\Queries;

use AIArmada\Feedback\Data\FeedbackAnalyticsData;
use AIArmada\Feedback\Features\Analytics\Api\AnalyticsApi;

final readonly class EloquentAnalyticsApi implements AnalyticsApi
{
    public function __construct(
        private FeedbackAnalyticsQuery $analytics,
    ) {}

    public function summaryForForm(string $formId): FeedbackAnalyticsData
    {
        return $this->analytics->summaryForForm($formId);
    }

    public function latestComments(string $formId, int $limit = 10): array
    {
        return $this->analytics->latestComments($formId, $limit);
    }

    public function dashboard(): array
    {
        return $this->analytics->dashboard();
    }
}
