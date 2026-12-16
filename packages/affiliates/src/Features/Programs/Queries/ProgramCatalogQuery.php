<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Programs\Queries;

use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionCatalogReader;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRulePreview;
use AIArmada\Affiliates\Features\Commissions\Api\CommissionRuleQuote;
use AIArmada\Affiliates\Features\Commissions\Api\VolumeTierReader;
use AIArmada\Affiliates\Features\Commissions\Api\VolumeTierSnapshot;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionPromotion;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateCommissionRule;
use AIArmada\Affiliates\Features\Commissions\Models\AffiliateVolumeTier;
use AIArmada\Affiliates\Features\Programs\Api\MerchantCatalog;
use AIArmada\Affiliates\Features\Programs\Api\ProgramSnapshot;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramCreative;
use AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramPolicyVersion;
use AIArmada\Affiliates\Support\Catalog\CatalogCursor;
use AIArmada\Affiliates\Support\Catalog\CatalogRevision;
use AIArmada\Affiliates\Support\Catalog\PromotableRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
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
            ? $this->buildSnapshot($program, null, max(1, (int) config('affiliates.catalog.max_subjects', 500)))
            : null;
    }

    public function previewById(string $programId): ProgramSnapshot
    {
        $program = AffiliateProgram::query()->findOrFail($programId);

        return $this->buildSnapshot($program, null, max(1, (int) config('affiliates.catalog.max_subjects', 500)));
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
            ->map(fn (AffiliateProgram $program): array => $this->programListRow($program))
            ->all());
    }

    /** @return array{data: list<array{program_id: string, name: string, slug: string, status: string, currency: string, cookie_days: int}>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string} */
    public function availableProgramsPage(?string $cursor = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $base = AffiliateProgram::query()->active()->public();
        $total = (clone $base)->count();
        $query = (clone $base)->orderBy('id')->limit($limit + 1);

        if ($cursor !== null && $cursor !== '') {
            $cursorId = $this->decodeCursor($cursor)['id'] ?? null;

            if (! is_string($cursorId) || ! Str::isUuid($cursorId)) {
                throw new InvalidArgumentException('Catalog cursor is invalid.');
            }

            $query->where('id', '>', $cursorId);
        }

        $rows = $query->get();
        $hasMore = $rows->count() > $limit;
        $page = $hasMore ? $rows->slice(0, $limit) : $rows;
        $last = $page->last();

        return [
            'data' => array_values($page->map(fn (AffiliateProgram $program): array => $this->programListRow($program))->all()),
            'next_cursor' => $hasMore && $last instanceof AffiliateProgram ? $this->encodeCursor(['id' => (string) $last->getKey()]) : null,
            'has_more' => $hasMore,
            'complete' => ! $hasMore,
            'total' => (int) $total,
            'revision' => $this->programListRevision(),
        ];
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string} */
    public function subjectsPage(string $programId, ?string $cursor = null, int $limit = 100): array
    {
        $limit = max(1, min(500, $limit));
        $program = AffiliateProgram::query()->findOrFail($programId);
        $source = $this->subjectSourcePage($program, $cursor, $limit);
        $resolved = $this->resolveSubjects($program, $source['data']);
        $revision = $this->canonicalRevision($program, (string) $source['revision'], CarbonImmutable::now());

        return [
            'data' => $resolved,
            'next_cursor' => $source['next_cursor'],
            'has_more' => $source['has_more'],
            'complete' => $source['complete'],
            'total' => (int) $source['total'],
            'revision' => $revision,
        ];
    }

    /** @return array{data: list<array<string, mixed>>, next_cursor: string|null, has_more: bool, complete: bool, total: int, revision: string} */
    private function subjectSourcePage(AffiliateProgram $program, ?string $cursor, int $limit): array
    {
        $programId = (string) $program->getKey();

        return $this->promotables->hasProviders()
            ? $this->promotables->page($programId, $cursor, $limit)
            : $this->commissionCatalog->fallbackSubjectsPage($programId, $cursor, $limit);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function resolveSubjects(AffiliateProgram $program, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $defaultType = $program->commission_type->value;
        $contexts = array_map(static fn (array $row): array => array_merge(
            is_array($row['context'] ?? null) ? $row['context'] : [],
            [
                'subject_type' => $row['subject_type'] ?? null,
                'subject_key' => $row['subject_key'] ?? null,
            ],
        ), $rows);
        $quotes = $this->rules->previewCatalogRules((string) $program->getKey(), $contexts);

        return array_map(
            fn (array $row, int $index): array => $this->resolveSubject($program, $row, $defaultType, $quotes[$index] ?? null),
            $rows,
            array_keys($rows),
        );
    }

    /** @return array{program_id: string, name: string, slug: string, status: string, currency: string, cookie_days: int} */
    private function programListRow(AffiliateProgram $program): array
    {
        return [
            'program_id' => (string) $program->getKey(),
            'name' => $program->name,
            'slug' => $program->slug,
            'status' => $program->status->value,
            'currency' => (string) ($program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR')),
            'cookie_days' => $program->cookie_lifetime_days,
        ];
    }

    private function programListRevision(): string
    {
        $hash = hash_init('sha256');

        foreach (AffiliateProgram::query()->active()->public()->orderBy('id')->cursor() as $program) {
            hash_update($hash, CatalogRevision::json($this->programFacts($program)) . "\n");
        }

        return hash_final($hash);
    }

    /** @return array<string, mixed> */
    private function programFacts(AffiliateProgram $program): array
    {
        return [
            'program_id' => (string) $program->getKey(),
            'name' => $program->name,
            'slug' => $program->slug,
            'description' => $program->description,
            'status' => $program->status->value,
            'visibility' => $program->visibility->value,
            'requires_approval' => (bool) $program->requires_approval,
            'commission_type' => $program->commission_type->value,
            'default_rate_bp' => (int) $program->default_commission_rate_basis_points,
            'currency' => (string) ($program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR')),
            'cookie_days' => (int) $program->cookie_lifetime_days,
            'starts_at' => $program->starts_at?->toIso8601String(),
            'ends_at' => $program->ends_at?->toIso8601String(),
            'paused_at' => $program->paused_at?->toIso8601String(),
            'archived_at' => $program->archived_at?->toIso8601String(),
            'terms_url' => $program->terms_url,
            'eligibility_rules' => $program->eligibility_rules,
            'metadata' => $program->metadata,
            'owner_type' => $program->owner_type,
            'owner_id' => $program->owner_id === null ? null : (string) $program->owner_id,
            'updated_at' => $program->updated_at?->toIso8601String(),
        ];
    }

    private function canonicalRevision(AffiliateProgram $program, string $subjectRevision, CarbonImmutable $at): string
    {
        return CatalogRevision::hash('affiliate-catalog-v3', [
            'program' => $this->programFacts($program),
            'subjects' => $subjectRevision,
            'caps' => [
                'minimum_minor' => max(0, (int) config('affiliates.commissions.minimum_minor', 0)),
                'maximum_minor' => config('affiliates.commissions.maximum_minor') === null
                    ? null
                    : (int) config('affiliates.commissions.maximum_minor'),
            ],
            'rules' => $this->rulesDigest((string) $program->getKey(), $at),
            'promotions' => $this->promotionsDigest((string) $program->getKey(), $at),
            'volume_tiers' => $this->volumeTiersDigest((string) $program->getKey()),
            'creatives' => $this->creativesDigest((string) $program->getKey()),
            'policies' => $this->policiesDigest((string) $program->getKey()),
        ]);
    }

    private function rulesDigest(string $programId, CarbonImmutable $at): string
    {
        $hash = hash_init('sha256');

        $query = AffiliateCommissionRule::query()
            ->active($at)
            ->where(function ($query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->orderBy('id');

        foreach ($query->cursor() as $rule) {
            hash_update($hash, CatalogRevision::json([
                'id' => (string) $rule->getKey(),
                'program_id' => $rule->program_id,
                'name' => $rule->name,
                'rule_type' => $rule->rule_type->value,
                'priority' => (int) $rule->priority,
                'conditions' => $rule->conditions,
                'commission_type' => $rule->commission_type->value,
                'commission_value' => (int) $rule->commission_value,
                'starts_at' => $rule->starts_at?->toIso8601String(),
                'ends_at' => $rule->ends_at?->toIso8601String(),
                'is_active' => (bool) $rule->is_active,
                'metadata' => $rule->metadata,
            ]) . "\n");
        }

        return hash_final($hash);
    }

    private function promotionsDigest(string $programId, CarbonImmutable $at): string
    {
        $hash = hash_init('sha256');

        $query = AffiliateCommissionPromotion::query()
            ->active($at)
            ->where(function ($query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->orderBy('id');

        foreach ($query->cursor() as $promotion) {
            hash_update($hash, CatalogRevision::json([
                'id' => (string) $promotion->getKey(),
                'program_id' => $promotion->program_id,
                'name' => $promotion->name,
                'description' => $promotion->description,
                'bonus_type' => $promotion->bonus_type,
                'bonus_value' => (int) $promotion->bonus_value,
                'conditions' => $promotion->conditions,
                'starts_at' => $promotion->starts_at->toIso8601String(),
                'ends_at' => $promotion->ends_at->toIso8601String(),
                'max_uses' => $promotion->max_uses,
                'current_uses' => (int) $promotion->current_uses,
                'affiliate_ids' => $promotion->affiliate_ids,
            ]) . "\n");
        }

        return hash_final($hash);
    }

    private function volumeTiersDigest(string $programId): string
    {
        $hash = hash_init('sha256');

        $query = AffiliateVolumeTier::query()
            ->where(function ($query) use ($programId): void {
                $query->whereNull('program_id')->orWhere('program_id', $programId);
            })
            ->orderBy('id');

        foreach ($query->cursor() as $tier) {
            hash_update($hash, CatalogRevision::json([
                'id' => (string) $tier->getKey(),
                'program_id' => $tier->program_id,
                'name' => $tier->name,
                'min_volume_minor' => (int) $tier->min_volume_minor,
                'max_volume_minor' => $tier->max_volume_minor !== null ? (int) $tier->max_volume_minor : null,
                'commission_rate_basis_points' => (int) $tier->commission_rate_basis_points,
                'currency' => $tier->currencyCode(),
                'period' => $tier->period,
            ]) . "\n");
        }

        return hash_final($hash);
    }

    private function creativesDigest(string $programId): string
    {
        $hash = hash_init('sha256');
        $mediaEnabled = $this->mediaEnabled();

        $query = AffiliateProgramCreative::query()
            ->where('program_id', $programId);

        if ($mediaEnabled) {
            $query->with('media');
        }

        foreach ($query->lazyById(100) as $creative) {
            $media = $mediaEnabled
                ? $creative->getRelation('media')->map(static fn ($item): array => [
                    'id' => (string) $item->getKey(),
                    'collection_name' => $item->collection_name,
                    'file_name' => $item->file_name,
                    'mime_type' => $item->mime_type,
                    'disk' => $item->disk,
                    'size' => (int) $item->size,
                    'updated_at' => $item->updated_at?->toIso8601String(),
                    'full_url' => $item->getFullUrl(),
                    'custom_properties' => $item->custom_properties,
                    'generated_conversions' => $item->generated_conversions,
                    'responsive_images' => $item->responsive_images,
                ])->sortBy('id')->values()->all()
                : [];

            hash_update($hash, CatalogRevision::json([
                'id' => (string) $creative->getKey(),
                'type' => $creative->type,
                'name' => $creative->name,
                'description' => $creative->description,
                'width' => $creative->width,
                'height' => $creative->height,
                'destination_url' => $creative->safeDestinationUrl(),
                'tracking_code' => $creative->tracking_code,
                'metadata' => $creative->metadata,
                'asset_url' => $this->creativeAssetUrl($creative),
                'media' => $media,
            ]) . "\n");
        }

        return hash_final($hash);
    }

    private function mediaEnabled(): bool
    {
        $model = config('media-library.media_model');

        return is_string($model) && $model !== '' && class_exists($model);
    }

    private function creativeAssetUrl(AffiliateProgramCreative $creative): ?string
    {
        return $this->mediaEnabled() ? $creative->getAssetUrl() : null;
    }

    private function policiesDigest(string $programId): string
    {
        $hash = hash_init('sha256');

        $query = AffiliateProgramPolicyVersion::query()
            ->where('program_id', $programId)
            ->orderBy('id');

        foreach ($query->cursor() as $policy) {
            hash_update($hash, CatalogRevision::json([
                'id' => (string) $policy->getKey(),
                'program_id' => $policy->program_id,
                'version_number' => (int) $policy->version_number,
                'status' => $policy->status,
                'commission_type' => $policy->commission_type->value,
                'commission_value' => (int) $policy->commission_value,
                'cookie_lifetime_days' => $policy->cookie_lifetime_days,
                'maturity_days' => $policy->maturity_days,
                'qualification_event' => $policy->qualification_event,
                'terms_snapshot' => $policy->terms_snapshot,
                'effective_from' => $policy->effective_from?->toIso8601String(),
                'effective_until' => $policy->effective_until?->toIso8601String(),
                'published_at' => $policy->published_at?->toIso8601String(),
            ]) . "\n");
        }

        return hash_final($hash);
    }

    private function buildSnapshot(AffiliateProgram $program, ?string $cursor, int $limit): ProgramSnapshot
    {
        $source = $this->subjectSourcePage($program, $cursor, $limit);
        $subjects = $this->resolveSubjects($program, $source['data']);
        $complete = $source['complete'] === true && ! $source['has_more'] && $source['next_cursor'] === null;
        $revision = $this->canonicalRevision($program, (string) $source['revision'], CarbonImmutable::now());
        $defaultType = $program->commission_type->value;

        $payload = [
            'version' => 'v2',
            'revision' => $revision,
            'subjects_complete' => $complete,
            'subjects_total' => (int) $source['total'],
            'complete' => $complete,
            'has_more' => (bool) $source['has_more'],
            'next_cursor' => $source['next_cursor'],
            'truncated' => ! $complete && $source['next_cursor'] === null && ! $source['has_more'],
            'program_id' => (string) $program->getKey(),
            'currency' => $program->getAttribute('currency') ?? config('affiliates.currency.default', 'MYR'),
            'cookie_days' => $program->cookie_lifetime_days,
            'base' => [
                'commission_type' => $defaultType,
                'default_rate_bp' => (int) $program->default_commission_rate_basis_points,
            ],
            'subjects' => $subjects,
            'creatives' => (function () use ($program): array {
                $query = AffiliateProgramCreative::query()->where('program_id', $program->id);

                if ($this->mediaEnabled()) {
                    $query->with('media');
                }

                return $query->orderBy('id')->get()
                    ->map(fn (AffiliateProgramCreative $creative): array => [
                        'id' => (string) $creative->getKey(),
                        'type' => $creative->type,
                        'name' => $creative->name,
                        'description' => $creative->description,
                        'asset_url' => $this->creativeAssetUrl($creative),
                        'destination_url' => $creative->safeDestinationUrl(),
                        'width' => $creative->width,
                        'height' => $creative->height,
                        'tracking_code' => $creative->tracking_code,
                        'metadata' => $creative->metadata,
                    ])->all();
            })(),
            'variable_extras' => [
                'volume_tiers' => $this->volumeTiers($program),
                'promotions' => $this->commissionCatalog->activePromotions((string) $program->getKey()),
            ],
        ];

        return new ProgramSnapshot(
            programId: (string) $program->getKey(),
            currency: (string) $payload['currency'],
            payload: $payload,
        );
    }

    /**
     * @param  array<string, mixed>  $subject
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

    /** @param array<string, mixed> $payload */
    private function encodeCursor(array $payload): string
    {
        return CatalogCursor::encode($payload);
    }

    /** @return array<string, mixed> */
    private function decodeCursor(string $cursor): array
    {
        return CatalogCursor::decode($cursor);
    }
}
