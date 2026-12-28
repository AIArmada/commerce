<?php

declare(strict_types=1);

namespace AIArmada\Feedback\Features\Responses\Queries;

use AIArmada\Feedback\Data\NpsResultData;
use AIArmada\Feedback\Features\Responses\Models\FeedbackAnswer;
use Illuminate\Database\Eloquent\Builder;

final class NpsCalculator
{
    public function calculate(?string $formId = null, ?string $questionKey = null): NpsResultData
    {
        $query = AnswerQuestionFilter::apply(
            FeedbackAnswer::query()->whereNotNull('score'),
            $formId,
            $questionKey,
            $questionKey === null ? ['nps'] : [],
        );

        return $this->aggregate($query);
    }

    public function forSubject(string $subjectType, string $subjectId, ?string $formId): NpsResultData
    {
        $answers = FeedbackAnswer::query()->whereNotNull('score')
            ->whereHas('response', fn (Builder $query) => $query
                ->where('subject_type', $subjectType)
                ->where('subject_id', $subjectId));

        return $this->aggregate(AnswerQuestionFilter::apply($answers, $formId, types: ['nps']));
    }

    /** @param Builder<FeedbackAnswer> $query */
    private function aggregate(Builder $query): NpsResultData
    {
        $counts = $query
            ->selectRaw('
                COUNT(CASE WHEN score >= 9 THEN 1 END) as promoters,
                COUNT(CASE WHEN score BETWEEN 7 AND 8 THEN 1 END) as passives,
                COUNT(CASE WHEN score <= 6 THEN 1 END) as detractors,
                COUNT(*) as total
            ')
            ->first();

        $total = (int) ($counts->total ?? 0);

        if ($total === 0) {
            return new NpsResultData(
                score: null,
                promoterCount: 0,
                passiveCount: 0,
                detractorCount: 0,
                responseCount: 0,
                promoterPercentage: 0.0,
                passivePercentage: 0.0,
                detractorPercentage: 0.0,
            );
        }

        $promoters = (int) ($counts->promoters ?? 0);
        $passives = (int) ($counts->passives ?? 0);
        $detractors = (int) ($counts->detractors ?? 0);

        $promoterPct = ($promoters / $total) * 100;
        $detractorPct = ($detractors / $total) * 100;

        return new NpsResultData(
            score: (int) round($promoterPct - $detractorPct),
            promoterCount: $promoters,
            passiveCount: $passives,
            detractorCount: $detractors,
            responseCount: $total,
            promoterPercentage: round($promoterPct, 2),
            passivePercentage: round(($passives / $total) * 100, 2),
            detractorPercentage: round($detractorPct, 2),
        );
    }
}
