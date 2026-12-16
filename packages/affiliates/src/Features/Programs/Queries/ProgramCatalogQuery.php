<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCatalogReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRulePreview;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleQuote;
use AIArmada\Affiliates\Features\Commissions\Api\VolumeTierReader;
use AIArmada\Affiliates\Features\Commissions\Api\VolumeTierSnapshot;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramSnapshot;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\Affiliates\Support\Catalog\PromotableRegistry;
use Illuminate\Support\Collection;
use InvalidArgumentException;

final readonly class ProgramCatalogQuery implements MerchantCatalog
{
    public function __construct(
        private CommissionRulePreview $rules,
        private PromotableRegistry $promotables,
        private VolumeTierReader $tiers,
        private CommissionCatalogReader $commissionCatalog,
    ) {}

    public function snapshotById(string $programId): ?ProgramSnapshot
    {
        $program = AffiliateProgram::query()->whereKey($programId)->first();

        return $program instanceof AffiliateProgram && $program->isOpen()
            ? $this->buildSnapshot($program)
            : null;
    }

    public function previewById(string $programId): ProgramSnapshot
    {
        return $this->buildSnapshot(AffiliateProgram::query()->findOrFail($programId));
    }

    public function mirrorableProgramIds(int $limit = 100): array
    {
        return array_values(AffiliateProgram::query()
            ->active()
            ->public()
            ->orderBy('id')
            ->limit(max(1, $limit))
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function availablePrograms(): array
    {
        return array_values(AffiliateProgram::query()
            ->active()
            ->public()
            ->orderBy('id')
            ->get()
            ->map(fn (AffiliateProgram $program): array => [
                'program_id' => (string) $program->getKey(),
                'name' => $program->name,
                'slug' => $program->slug,
                'status' => $program->status->value,
                'currency' => (string) ($program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR')),
                'cookie_days' => $program->cookie_lifetime_days,
            ])->all());
    }

    /** @return array{data: list<array{program_id: string, name: string, slug: string, status: string, currency: string, cookie_days: int}>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string} */
    public function availableProgramsPage(?string $cursor = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $base = AffiliateProgram::query()->active()->public();
        $total = (clone $base)->count();
        $maxUpdatedAt = (clone $base)->max('updated_at');

        $query = (clone $base)->orderBy('id')->limit($limit + 1);

        if ($cursor !== null && $cursor !== '') {
            $cursorId = $this->decodeCursor($cursor)['id'] ?? null;

            if (! is_string($cursorId) || $cursorId === '') {
                throw new InvalidArgumentException('Catalog cursor is invalid.');
            }

            $query->where('id', '>', $cursorId);
        }

        $rows = $query->get();
        $hasMore = $rows->count() > $limit;
        $page = $hasMore ? $rows->slice(0, $limit) : $rows;
        $last = $page->last();

        return [
            'data' => array_values($page->map(fn (AffiliateProgram $program): array => [
                'program_id' => (string) $program->getKey(),
                'name' => $program->name,
                'slug' => $program->slug,
                'status' => $program->status->value,
                'currency' => (string) ($program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR')),
                'cookie_days' => $program->cookie_lifetime_days,
            ])->all()),
            'next_cursor' => $hasMore && $last instanceof AffiliateProgram ? $this->encodeCursor(['id' => (string) $last->getKey()]) : null,
            'has_more' => $hasMore,
            'complete' => ! $hasMore,
            'total' => (int) $total,
            'revision' => (string) hash('sha256', implode('|', [
                'programs',
                (string) $total,
                $maxUpdatedAt !== null ? (string) $maxUpdatedAt : '',
            ])),
        ];
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string} */
    public function subjectsPage(string $programId, ?string $cursor = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $program = AffiliateProgram::query()->findOrFail($programId);

        $subjects = $this->allSubjects((string) $program->getKey())
            ->sortBy([
                ['subject_type', 'asc'],
                ['subject_key', 'asc'],
            ])
            ->values();

        $total = $subjects->count();
        $revision = hash('sha256', implode('|', [
            'subjects',
            (string) $program->getKey(),
            (string) $total,
            $program->updated_at?->toIso8601String() ?? '',
        ]));

        if ($cursor !== null && $cursor !== '') {
            $decoded = $this->decodeCursor($cursor);
            $cursorType = is_string($decoded['t'] ?? null) ? $decoded['t'] : '';
            $cursorKey = is_string($decoded['k'] ?? null) ? $decoded['k'] : '';
            $subjects = $subjects->filter(static fn (array $subject): bool => [$subject['subject_type'], $subject['subject_key']] > [$cursorType, $cursorKey])->values();
        }

        $page = $subjects->slice(0, $limit);
        $hasMore = $subjects->count() > $limit;
        $last = $page->last();

        $defaultType = $program->commission_type->value;
        $contexts = $page->map(static fn (array $subject): array => array_merge($subject['context'], [
            'subject_type' => $subject['subject_type'],
            'subject_key' => $subject['subject_key'],
        ]))->all();
        $quotes = $this->rules->previewCatalogRules((string) $program->getKey(), array_values($contexts));
        $resolved = $page->map(fn (array $subject, int $index): array => $this->resolveSubject($program, $subject, $defaultType, $quotes[$index]))->values()->all();

        return [
            'data' => array_values($resolved),
            'next_cursor' => $hasMore && is_array($last) ? $this->encodeCursor(['t' => (string) $last['subject_type'], 'k' => (string) $last['subject_key']]) : null,
            'has_more' => $hasMore,
            'complete' => ! $hasMore,
            'total' => (int) $total,
            'revision' => (string) $revision,
        ];
    }

    /**
     * @return Collection<int, array{subject_type: string, subject_key: string, title: string, url: string, amount_minor: int|null, currency: string|null, context: array<string, mixed>}>
     */
    private function allSubjects(string $programId): Collection
    {
        $providerSubjects = $this->promotables->all($programId, PHP_INT_MAX);

        if ($providerSubjects->isNotEmpty()) {
            return $providerSubjects->values();
        }

        /** @var list<array{subject_type: string, subject_key: string, title: string, url: string, amount_minor: int|null, currency: string|null, context: array<string, mixed>}> $rows */
        $rows = collect($this->commissionCatalog->fallbackSubjects($programId, PHP_INT_MAX))
            ->map(static fn (array $subject): array => [
                'subject_type' => $subject['subject_type'],
                'subject_key' => $subject['subject_key'],
                'title' => $subject['title'],
                'url' => $subject['url'],
                'amount_minor' => null,
                'currency' => null,
                'context' => $subject['context'],
            ])
            ->all();

        return collect($rows);
    }

    /** @param array<string, mixed> $payload */
    private function encodeCursor(array $payload): string
    {
        return mb_rtrim(strtr(base64_encode((string) json_encode($payload)), '+/', '-_'), '=');
    }

    /** @return array<string, mixed> */
    private function decodeCursor(string $cursor): array
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false) {
            throw new InvalidArgumentException('Catalog cursor is invalid.');
        }

        $payload = json_decode($decoded, true);

        return is_array($payload) ? $payload : [];
    }

    private function buildSnapshot(AffiliateProgram $program): ProgramSnapshot
    {
        $payload = $this->snapshot($program);

        return new ProgramSnapshot(
            programId: (string) $program->getKey(),
            currency: (string) $payload['currency'],
            payload: $payload,
        );
    }

    /** @return array<string, mixed> */
    private function snapshot(AffiliateProgram $program): array
    {
        $maxSubjects = max(1, (int) config('affiliates.catalog.max_subjects', 500));

        $allSubjects = $this->allSubjects((string) $program->getKey());
        $subjectsTotal = $allSubjects->count();
        $subjects = $allSubjects->take($maxSubjects);

        $defaultType = $program->commission_type->value;

        $subjects = $subjects->values();
        $contexts = $subjects->map(static fn (array $subject): array => array_merge($subject['context'], [
            'subject_type' => $subject['subject_type'],
            'subject_key' => $subject['subject_key'],
        ]))->all();
        $quotes = $this->rules->previewCatalogRules((string) $program->getKey(), array_values($contexts));
        $resolved = $subjects->map(fn (array $subject, int $index): array => $this->resolveSubject($program, $subject, $defaultType, $quotes[$index]));

        return [
            'version' => 'v2',
            'revision' => hash('sha256', implode('|', [
                'snapshot',
                (string) $program->getKey(),
                $program->updated_at?->toIso8601String() ?? '',
                (string) $subjectsTotal,
            ])),
            'subjects_complete' => $subjectsTotal <= $maxSubjects,
            'subjects_total' => $subjectsTotal,
            'program_id' => (string) $program->getKey(),
            'currency' => $program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR'),
            'cookie_days' => $program->cookie_lifetime_days,
            'base' => [
                'commission_type' => $defaultType,
                'default_rate_bp' => (int) $program->default_commission_rate_basis_points,
            ],
            'subjects' => $resolved->values()->all(),
            'creatives' => AffiliateProgramCreative::query()->where('program_id', $program->id)->with('media')->orderBy('id')->get()
                ->map(fn (AffiliateProgramCreative $creative): array => [
                    'id' => (string) $creative->getKey(),
                    'type' => $creative->type,
                    'name' => $creative->name,
                    'description' => $creative->description,
                    'asset_url' => $creative->getAssetUrl(),
                    'destination_url' => $creative->safeDestinationUrl(),
                    'width' => $creative->width,
                    'height' => $creative->height,
                    'tracking_code' => $creative->tracking_code,
                    'metadata' => $creative->metadata,
                ])->all(),
            'variable_extras' => [
                'volume_tiers' => $this->volumeTiers($program),
                'promotions' => $this->commissionCatalog->activePromotions((string) $program->getKey()),
            ],
        ];
    }

    /**
     * @param  array{subject_type: string, subject_key: string, title: string, url: string, amount_minor: int|null, currency: string|null, context: array<string, mixed>}  $subject
     * @return array<string, mixed>
     */
    private function resolveSubject(AffiliateProgram $program, array $subject, string $defaultType, ?CommissionRuleQuote $winner): array
    {
        $appliedIds = $winner === null ? [] : [$winner->id];

        if ($winner === null) {
            $effective = $defaultType === CommissionType::Fixed->value
                ? ['commission_type' => 'fixed', 'rate_bp' => null, 'fixed_minor' => (int) $program->default_commission_rate_basis_points]
                : ['commission_type' => 'percentage', 'rate_bp' => (int) $program->default_commission_rate_basis_points, 'fixed_minor' => null];
        } else {
            $effective = $winner->commissionType === CommissionType::Fixed->value
                ? ['commission_type' => 'fixed', 'rate_bp' => null, 'fixed_minor' => (int) $winner->value]
                : ['commission_type' => 'percentage', 'rate_bp' => (int) $winner->value, 'fixed_minor' => null];
        }

        return array_merge($subject, [
            'effective' => array_merge($effective, ['applied_rule_ids' => $appliedIds]),
            'caps' => [
                'minimum_minor' => (int) config('affiliates.commissions.minimum_minor', 0),
                'maximum_minor' => config('affiliates.commissions.maximum_minor'),
            ],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function volumeTiers(AffiliateProgram $program): array
    {
        return array_map(static fn (VolumeTierSnapshot $tier): array => [
            'min_volume_minor' => $tier->minVolumeMinor,
            'currency' => $tier->currency,
            'rate_bp' => $tier->rateBasisPoints,
        ], $this->tiers->forProgram((string) $program->getKey()));
    }
}
