<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Analytics\Api;

use AIArmada\Feedback\Data\FeedbackAnalyticsData;

interface AnalyticsApi
{
    public function summaryForForm(string $formId): FeedbackAnalyticsData;

    /** @return list<array{id: string, text_value: string}> */
    public function latestComments(string $formId, int $limit = 10): array;

    /** @return array<string, mixed> */
    public function dashboard(): array;
}
