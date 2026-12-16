<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Commissions\Queries;

use AIArmada\Affiliates\Enums\CommissionRuleType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCatalogReader;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Programs\Api\ProgramReferenceReader;
use AIArmada\Affiliates\Support\Catalog\CatalogCursor;
use AIArmada\Affiliates\Support\Catalog\CatalogRevision;
use InvalidArgumentException;

final readonly class CommissionCatalogQuery implements CommissionCatalogReader
{
    private const int MAX_FALLBACK_RULES = 500;

    private const int MAX_FALLBACK_SUBJECTS = 5000;

    public function __construct(private ProgramReferenceReader $programs) {}

    public function fallbackSubjectsPage(string $programId, ?string $cursor = null, int $limit = 100): array
    {
        $this->programs->assertReadable($programId);
        $limit = max(1, min(500, $limit));

        $rules = AffiliateCommissionRule::query()
            ->active()
            ->ordered()
            ->where(function ($query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->whereIn('rule_type', [CommissionRuleType::Product, CommissionRuleType::Category])
            ->orderBy('id')
            ->limit(self::MAX_FALLBACK_RULES + 1)
            ->get();

        $partial = $rules->count() > self::MAX_FALLBACK_RULES;
        $rules = $rules->take(self::MAX_FALLBACK_RULES);
        $subjects = [];
        $seen = [];

        foreach ($rules as $rule) {
            $rawConditions = $rule->getAttribute('conditions');
            $conditions = is_array($rawConditions) ? $rawConditions : [];
            ksort($conditions, SORT_STRING);

            foreach ($conditions as $field => $requirement) {
                if (! is_array($requirement) || ! isset($requirement['in']) || ! is_array($requirement['in'])) {
                    continue;
                }

                foreach ($requirement['in'] as $key) {
                    if (! is_string($key) && ! is_int($key)) {
                        continue;
                    }

                    $subjectType = $rule->rule_type === CommissionRuleType::Category ? 'category' : 'product';
                    $identity = $subjectType . ':' . (string) $key;

                    if (isset($seen[$identity])) {
                        continue;
                    }

                    if (count($subjects) >= self::MAX_FALLBACK_SUBJECTS) {
                        $partial = true;

                        break 3;
                    }

                    $seen[$identity] = true;
                    $subjects[] = [
                        'subject_type' => $subjectType,
                        'subject_key' => (string) $key,
                        'title' => (string) $key,
                        'url' => '/',
                        'amount_minor' => null,
                        'currency' => null,
                        'context' => [(string) $field => $key],
                    ];
                }
            }
        }

        usort($subjects, static function (array $left, array $right): int {
            $type = strcmp($left['subject_type'], $right['subject_type']);

            return $type !== 0 ? $type : strcmp($left['subject_key'], $right['subject_key']);
        });

        $after = null;

        if ($cursor !== null && $cursor !== '') {
            $decoded = CatalogCursor::decode($cursor);
            $afterType = is_string($decoded['t'] ?? null) ? $decoded['t'] : null;
            $afterKey = is_string($decoded['k'] ?? null) ? $decoded['k'] : null;

            if ($afterType === null || $afterKey === null || ! in_array($afterType, ['category', 'product'], true)) {
                throw new InvalidArgumentException('Catalog cursor is invalid.');
            }

            $after = ['t' => $afterType, 'k' => $afterKey];
        }

        if ($partial) {
            $page = array_slice($subjects, 0, $limit);

            return [
                'data' => $page,
                'next_cursor' => null,
                'has_more' => false,
                'complete' => false,
                'total' => count($page),
                'revision' => CatalogRevision::hash('fallback-partial', [$programId, $subjects]),
            ];
        }

        $remaining = $subjects;

        if ($after !== null) {
            $remaining = array_values(array_filter($subjects, static function (array $subject) use ($after): bool {
                $type = strcmp($subject['subject_type'], $after['t']);

                return $type > 0 || ($type === 0 && strcmp($subject['subject_key'], $after['k']) > 0);
            }));
        }

        $hasMore = count($remaining) > $limit;
        $page = array_slice($remaining, 0, $limit);
        $nextCursor = null;

        if ($page !== [] && $hasMore) {
            $last = $page[count($page) - 1];
            $nextCursor = CatalogCursor::encode(['t' => $last['subject_type'], 'k' => $last['subject_key']]);
        }

        return [
            'data' => $page,
            'next_cursor' => $nextCursor,
            'has_more' => $hasMore,
            'complete' => ! $hasMore,
            'total' => count($subjects),
            'revision' => CatalogRevision::hash('fallback', [$programId, $subjects]),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function activePromotions(string $programId): array
    {
        $this->programs->assertReadable($programId);

        return AffiliateCommissionPromotion::query()
            ->active()
            ->where(function ($query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->orderBy('id')
            ->get()
            ->map(fn (AffiliateCommissionPromotion $promotion): array => [
                'id' => (string) $promotion->getKey(),
                'name' => $promotion->name,
                'ends_at' => $promotion->ends_at->toIso8601String(),
            ])->all();
    }
}
