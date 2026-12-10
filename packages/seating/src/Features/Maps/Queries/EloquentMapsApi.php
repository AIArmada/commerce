<?php

declare(strict_types=1);

namespace AIArmada\Seating\Features\Maps\Queries;

use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use AIArmada\CommerceSupport\Support\OwnerScopeOverride;
use AIArmada\Seating\Contracts\SeatingMode;
use AIArmada\Seating\Data\SeatMapRef;
use AIArmada\Seating\Data\SeatMapSnapshot;
use AIArmada\Seating\Data\SeatOverviewData;
use AIArmada\Seating\Data\SeatSectionSnapshot;
use AIArmada\Seating\Data\SeatSelectionData;
use AIArmada\Seating\Data\SeatSnapshot;
use AIArmada\Seating\Enums\SeatStatus;
use AIArmada\Seating\Features\Maps\Actions\CreateAdmissionSeatMap;
use AIArmada\Seating\Features\Maps\Actions\DeleteSeatMap;
use AIArmada\Seating\Features\Maps\Actions\ManageSeatMapAttachment;
use AIArmada\Seating\Features\Maps\Actions\SaveSeatMap;
use AIArmada\Seating\Features\Maps\Api\MapsApi;
use AIArmada\Seating\Features\Maps\Api\SeatMapSyncData;
use AIArmada\Seating\Features\Maps\Models\Seat;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use AIArmada\Seating\Features\Maps\Models\SeatSection;
use AIArmada\Seating\Features\Maps\Persistence\SeatMapLayoutCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use InvalidArgumentException;
use RuntimeException;

final readonly class EloquentMapsApi implements MapsApi
{
    public function __construct(
        private SeatMapLayoutCache $cache,
        private SaveSeatMap $saveSeatMap,
        private DeleteSeatMap $deleteSeatMapAction,
        private CreateAdmissionSeatMap $createAdmissionSeatMap,
        private ManageSeatMapAttachment $attachments,
        private ResolveSeatMapForHostAction $resolveForHost,
    ) {}

    /** @return class-string<Model> */
    public function seatMapModelClass(): string
    {
        return SeatMap::class;
    }

    /** @return class-string<Model> */
    public function seatSectionModelClass(): string
    {
        return SeatSection::class;
    }

    /** @return class-string<Model> */
    public function seatModelClass(): string
    {
        return Seat::class;
    }

    public function createSeatMap(array $attributes, ?RecordReference $host = null): SeatMapRef
    {
        return $this->seatMapRef($this->saveSeatMap->handle($attributes, host: $host === null ? null : $this->hostModel($host)));
    }

    public function updateSeatMap(string $seatMapId, array $attributes, ?RecordReference $host = null): SeatMapRef
    {
        return $this->seatMapRef($this->saveSeatMap->handle($attributes, $this->seatMap($seatMapId), $host === null ? null : $this->hostModel($host)));
    }

    public function deleteSeatMap(string $seatMapId, ?RecordReference $host = null): bool
    {
        return $this->deleteSeatMapAction->handle($this->seatMap($seatMapId), $host === null ? null : $this->hostModel($host));
    }

    public function seatOverviewCounts(): SeatOverviewData
    {
        $seatMapCount = SeatMap::query()->forOwner()->count();
        $seatCounts = Seat::query()
            ->forOwner()
            ->selectRaw('COUNT(*) as total, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as blocked', [SeatStatus::Blocked->value])
            ->first();

        return new SeatOverviewData(
            seatMapCount: $seatMapCount,
            totalSeatCount: (int) ($seatCounts?->getAttribute('total') ?? 0),
            blockedSeatCount: (int) ($seatCounts?->getAttribute('blocked') ?? 0),
        );
    }

    public function resolveActiveMapId(?string $seatMapId, ?string $seatableType, ?string $seatableId): ?string
    {
        return $this->resolveMap($seatMapId, $seatableType, $seatableId, activeOnly: true)?->id;
    }

    public function resolveMap(?string $seatMapId, ?string $seatableType, ?string $seatableId, bool $activeOnly = true): ?SeatMapRef
    {
        $query = SeatMap::query();

        if ($activeOnly) {
            $query->active();
        }

        if ($seatMapId !== null && $seatMapId !== '') {
            $query->whereKey($seatMapId);
        } else {
            $type = $this->normaliseMorphType($seatableType);

            if ($type === null || $seatableId === null || $seatableId === '') {
                return null;
            }

            $query->where('seatable_type', $type)->where('seatable_id', $seatableId);
        }

        $map = $query->orderBy('created_at')->orderBy('id')->first();

        return $map instanceof SeatMap
            ? new SeatMapRef(
                id: (string) $map->getKey(),
                name: $map->name,
                slug: $map->slug,
                version: $map->version,
            )
            : null;
    }

    public function seatForSelection(string $seatId, string $mapId, ?string $sectionId = null): ?SeatSelectionData
    {
        $seat = Seat::query()
            ->whereKey($seatId)
            ->whereHas('section', fn (Builder $query): Builder => $query->where('seat_map_id', $mapId))
            ->when($sectionId !== null && $sectionId !== '', fn (Builder $query): Builder => $query->where('seat_section_id', $sectionId))
            ->first();

        if (! $seat instanceof Seat) {
            return null;
        }

        return new SeatSelectionData(
            id: (string) $seat->getKey(),
            sectionId: (string) $seat->seat_section_id,
            status: $seat->status->value,
        );
    }

    public function seatStatuses(string $mapId, ?string $sectionId = null): array
    {
        return Seat::query()
            ->whereHas('section', fn (Builder $query): Builder => $query->where('seat_map_id', $mapId))
            ->when($sectionId !== null && $sectionId !== '', fn (Builder $query): Builder => $query->where('seat_section_id', $sectionId))
            ->orderBy('id')
            ->get(['id', 'status'])
            ->mapWithKeys(static fn (Seat $seat): array => [(string) $seat->getKey() => $seat->status->value])
            ->all();
    }

    public function layout(string $mapId, ?string $sectionId = null): array
    {
        $scope = SeatMap::ownerScopeConfig();
        $owner = null;

        if ($scope->enabled) {
            $owner = OwnerContext::resolveConfigured($scope);
            OwnerContext::assertResolvedOrExplicitGlobal($owner);
        }

        $includeGlobal = $scope->enabled
            && ! OwnerScopeOverride::suppressIncludeGlobal()
            && $scope->includeGlobal;
        $map = SeatMap::query()->findOrFail($mapId);
        $logicalKey = sprintf(
            'seating.layout.%s.%s.%d.%s.%s',
            $scope->enabled ? 'owner' : 'disabled',
            (string) $map->getKey(),
            $map->version,
            $sectionId ?? 'all',
            $includeGlobal ? 'global' : 'private',
        );

        return $this->cache->remember($owner, $logicalKey, fn (): array => $this->buildLayout($map, $sectionId));
    }

    public function lockActiveMap(string $mapId): ?SeatMapSnapshot
    {
        $map = SeatMap::query()
            ->whereKey($mapId)
            ->where('status', 'active')
            ->lockForUpdate()
            ->first();

        if (! $map instanceof SeatMap) {
            return null;
        }

        return new SeatMapSnapshot(
            id: (string) $map->getKey(),
            name: $map->name,
            slug: $map->slug,
            version: $map->version,
            status: $map->status,
        );
    }

    public function lockMapForHost(string $mapId, RecordReference $host): void
    {
        OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)
            ->forHost($this->hostModel($host))
            ->whereKey($mapId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function lockSeatCandidates(
        string $mapId,
        int $limit,
        array $categoryPreferences = [],
        array $excludedSeatIds = [],
    ): array {
        if ($limit <= 0) {
            return [];
        }

        $now = CarbonImmutable::now();

        $query = Seat::query()
            ->with('section')
            ->whereHas('section', fn (Builder $query): Builder => $query->where('seat_map_id', $mapId))
            ->where('status', SeatStatus::Available->value)
            ->whereDoesntHave('holds', fn (Builder $query): Builder => $query
                ->withoutGlobalScope(OwnerScope::class)
                ->where('expires_at', '>', $now)
                ->whereNull('converted_at'))
            ->whereDoesntHave('activeAllocation', fn (Builder $query): Builder => $query
                ->withoutGlobalScope(OwnerScope::class))
            ->when($excludedSeatIds !== [], fn (Builder $query): Builder => $query->whereNotIn('id', $excludedSeatIds));

        if ($categoryPreferences !== []) {
            $placeholders = implode(',', array_fill(0, count($categoryPreferences), '?'));
            $query->orderByRaw("CASE WHEN category IN ({$placeholders}) THEN 0 ELSE 1 END", array_values($categoryPreferences));
        }

        $seats = $query
            ->orderBy('seat_section_id')
            ->orderBy('row_number')
            ->orderBy('column_number')
            ->orderBy('id')
            ->limit($limit)
            ->lock('for update skip locked')
            ->get();

        return array_values($seats
            ->map(fn (Seat $seat): SeatSnapshot => $this->seatSnapshot($seat))
            ->all());
    }

    public function seats(array $seatIds): array
    {
        if ($seatIds === []) {
            return [];
        }

        $seats = Seat::query()
            ->with('section')
            ->whereKey($seatIds)
            ->orderBy('seat_section_id')
            ->orderBy('row_number')
            ->orderBy('column_number')
            ->orderBy('id')
            ->get();

        return array_values($seats
            ->map(fn (Seat $seat): SeatSnapshot => $this->seatSnapshot($seat))
            ->all());
    }

    public function lockSeats(array $seatIds): array
    {
        if ($seatIds === []) {
            return [];
        }

        $seats = Seat::query()
            ->with('section')
            ->whereKey($seatIds)
            ->orderBy('seat_section_id')
            ->orderBy('row_number')
            ->orderBy('column_number')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return array_values($seats
            ->map(fn (Seat $seat): SeatSnapshot => $this->seatSnapshot($seat))
            ->all());
    }

    public function lockSections(array $sectionIds): array
    {
        if ($sectionIds === []) {
            return [];
        }

        $sections = SeatSection::query()
            ->whereKey($sectionIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return array_values($sections
            ->map(fn (SeatSection $section): SeatSectionSnapshot => $this->sectionSnapshot($section))
            ->all());
    }

    public function lockSection(string $sectionId): ?SeatSectionSnapshot
    {
        $mapId = SeatSection::query()->whereKey($sectionId)->value('seat_map_id');

        if (! is_string($mapId) || $this->lockActiveMap($mapId) === null) {
            return null;
        }

        $section = SeatSection::query()
            ->whereKey($sectionId)
            ->where('seat_map_id', $mapId)
            ->lockForUpdate()
            ->first();

        return $section instanceof SeatSection
            ? $this->sectionSnapshot($section)
            : null;
    }

    public function createAdmissionSeatMap(RecordReference $host, array $seating): SeatMapRef
    {
        return $this->seatMapRef($this->createAdmissionSeatMap->handle($this->hostModel($host), $seating));
    }

    public function seatSectionsForSeatMap(string $seatMapId): array
    {
        $sections = SeatSection::query()
            ->where('seat_map_id', $seatMapId)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return array_values($sections
            ->map(fn (SeatSection $section): SeatSectionSnapshot => $this->sectionSnapshot($section))
            ->all());
    }

    public function attachSeatMapToHost(RecordReference $host, string $seatMapId): void
    {
        $this->attachments->attach($this->hostModel($host), $seatMapId);
    }

    public function detachSeatMapFromHost(RecordReference $host, string $seatMapId): void
    {
        $this->attachments->detach($this->hostModel($host), $seatMapId);
    }

    public function lockSeatMapsForHostSync(array $seatMapIds, string $seatableType, string $seatableId): array
    {
        $maps = SeatMap::forOwner()
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('id', $seatMapIds)
                ->orWhere(fn (Builder $attached): Builder => $attached
                    ->where('seatable_type', $seatableType)
                    ->where('seatable_id', $seatableId)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return array_values($maps
            ->map(static fn (SeatMap $map): SeatMapSyncData => new SeatMapSyncData(
                id: (string) $map->getKey(),
                seatableType: $map->seatable_type !== null ? (string) $map->seatable_type : null,
                seatableId: $map->seatable_id !== null ? (string) $map->seatable_id : null,
            ))
            ->all());
    }

    public function resolveSeatMapIdForHost(string $hostType, string $hostId): ?string
    {
        $map = $this->resolveForHost->handle($this->hostModel(new RecordReference($hostType, $hostId)), SeatingMode::Assigned);

        return $map instanceof SeatMap ? (string) $map->getKey() : null;
    }

    public function lockUnchangedSeatMapAttachment(string $seatMapId): string
    {
        $map = SeatMap::query()->findOrFail($seatMapId);

        return (string) $this->resolveForHost->lockUnchangedAttachment($map)->getKey();
    }

    public function deleteSeatMapsForHost(string $seatableType, string $seatableId): void
    {
        SeatMap::query()
            ->where('seatable_type', $seatableType)
            ->where('seatable_id', $seatableId)
            ->chunkById(200, function (iterable $maps): void {
                foreach ($maps as $map) {
                    $this->deleteSeatMapAction->handle($map);
                }
            });
    }

    private function seatMap(string $seatMapId): SeatMap
    {
        /** @var SeatMap $map */
        $map = OwnerUiScope::apply(SeatMap::query(), includeGlobal: false)->whereKey($seatMapId)->firstOrFail();

        return $map;
    }

    private function seatMapRef(SeatMap $map): SeatMapRef
    {
        return new SeatMapRef(
            id: (string) $map->getKey(),
            name: $map->name,
            slug: $map->slug,
            version: $map->version,
        );
    }

    private function hostModel(RecordReference $host): Model
    {
        $class = Relation::getMorphedModel($host->type) ?? $host->type;

        if (! is_string($class) || ! is_a($class, Model::class, true)) {
            throw new InvalidArgumentException(sprintf('Seat-map host type [%s] must be an Eloquent model class-string.', $host->type));
        }

        return $class::query()->findOrFail($host->id);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildLayout(SeatMap $map, ?string $sectionId): array
    {
        $loadedSections = $map->sections()
            ->when($sectionId !== null && $sectionId !== '', fn (Builder $query): Builder => $query->whereKey($sectionId))
            ->orderBy('sort_order')
            ->with(['seats' => fn ($query) => $query->orderBy('row_number')->orderBy('column_number')])
            ->get();

        $sections = [];
        $seats = [];
        $maxRows = 0;
        $maxCols = 0;

        foreach ($loadedSections as $section) {
            $sectionSeats = [];

            foreach ($section->seats as $seat) {
                $maxRows = max($maxRows, $seat->row_number);
                $maxCols = max($maxCols, $seat->column_number);
                $sectionSeats[] = [
                    'id' => $seat->id,
                    'section' => $section->code,
                    'row' => $seat->row_label,
                    'label' => $seat->seat_label,
                    'column' => $seat->column_number,
                    'category' => $seat->category,
                ];
            }

            array_push($seats, ...$sectionSeats);
            $sections[] = [
                'id' => $section->id,
                'code' => $section->code,
                'name' => $section->name,
                'sort_order' => $section->sort_order,
                'seats' => $sectionSeats,
            ];
        }

        return [
            'map' => [
                'id' => $map->id,
                'name' => $map->name,
                'slug' => $map->slug,
            ],
            'sections' => $sections,
            'seats' => $seats,
            'bounds' => [
                'rows' => $maxRows,
                'cols' => $maxCols,
            ],
        ];
    }

    private function seatSnapshot(Seat $seat): SeatSnapshot
    {
        $section = $seat->getRelationValue('section');

        if (! $section instanceof SeatSection) {
            throw new RuntimeException(sprintf('Seat %s does not belong to a seat section.', $seat->getKey()));
        }

        return new SeatSnapshot(
            id: (string) $seat->getKey(),
            sectionId: (string) $section->getKey(),
            sectionCode: $section->code,
            sectionName: $section->name,
            sectionCapacity: $section->capacity,
            status: $seat->status->value,
            category: $seat->category,
            rowLabel: $seat->row_label,
            seatLabel: $seat->seat_label,
            rowNumber: $seat->row_number,
            columnNumber: $seat->column_number,
            ownerType: $seat->getAttribute('owner_type'),
            ownerId: $seat->getAttribute('owner_id'),
        );
    }

    private function sectionSnapshot(SeatSection $section): SeatSectionSnapshot
    {
        return new SeatSectionSnapshot(
            id: (string) $section->getKey(),
            seatMapId: (string) $section->seat_map_id,
            name: $section->name,
            code: $section->code,
            sortOrder: $section->sort_order,
            capacity: $section->capacity,
            ownerType: $section->getAttribute('owner_type'),
            ownerId: $section->getAttribute('owner_id'),
        );
    }

    private function normaliseMorphType(?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_string($class) || ! is_a($class, Model::class, true)) {
            return null;
        }

        /** @var Model $model */
        $model = new $class;

        return $model->getMorphClass();
    }
}
