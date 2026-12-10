<?php

declare(strict_types=1);

namespace AIArmada\FilamentCustomers\Pages;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\ModelClassGuard;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Customers\Features\Segmentation\Api\SegmentationApi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class SegmentRebuildPage extends Page
{
    protected static string | BackedEnum | null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected string $view = 'filament-customers::pages.segment-rebuild';

    protected static ?string $slug = 'segment-rebuild';

    public static function getNavigationGroup(): string | UnitEnum | null
    {
        return config('filament-customers.navigation.group');
    }

    public static function getNavigationSort(): ?int
    {
        $sort = config('filament-customers.pages.navigation_sort.segment_rebuild');

        return is_numeric($sort) ? (int) $sort : null;
    }

    public static function getNavigationLabel(): string
    {
        return 'Rebuild Segments';
    }

    public function getTitle(): string
    {
        return 'Segment Rebuild';
    }

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user !== null && Gate::forUser($user)->allows('viewAny', self::segmentModelClass());
    }

    /**
     * @return array<int, array{id: string, name: string, type: string, customer_count: int}>
     */
    public function getSegments(): array
    {
        $query = self::segmentModelClass()::query();

        if (OwnerScopeConfigFactory::fromConfig('customers.owner')->enabled) {
            $query = OwnerUiScope::apply($query, includeGlobal: false);
        }

        return $query
            ->withCount('customers')
            ->orderBy('name')
            ->limit(100)
            ->get()
            ->map(fn (Model $segment) => [
                'id' => (string) $segment->getKey(),
                'name' => (string) $segment->getAttribute('name'),
                'type' => (bool) $segment->getAttribute('is_automatic') ? 'Automatic' : 'Manual',
                'customer_count' => (int) $segment->getAttribute('customers_count'),
            ])
            ->all();
    }

    public function rebuildSegment(string $segmentId): void
    {
        $user = Filament::auth()->user();
        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('viewAny', self::segmentModelClass());

        $segmentModel = self::segmentModelClass();
        $segment = OwnerScopeConfigFactory::fromConfig('customers.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner($segmentModel, $segmentId, includeGlobal: false)
            : $segmentModel::find($segmentId);

        if ($segment === null) {
            Notification::make()
                ->title('Segment not found')
                ->danger()
                ->send();

            return;
        }

        if (! (bool) $segment->getAttribute('is_automatic')) {
            Notification::make()
                ->title('Manual segments cannot be rebuilt')
                ->warning()
                ->send();

            return;
        }

        Gate::forUser($user)->authorize('rebuild', $segment);

        Artisan::queue('customers:rebuild-segments', [
            '--segment' => $segment->getKey(),
            ...$this->ownerCommandOptions(),
        ]);

        Notification::make()
            ->title("Segment '" . (string) $segment->getAttribute('name') . "' rebuild initiated")
            ->success()
            ->send();
    }

    public function rebuildAllSegments(): void
    {
        $user = Filament::auth()->user();
        abort_unless($user !== null, 403);
        Gate::forUser($user)->authorize('viewAny', self::segmentModelClass());

        $query = self::segmentModelClass()::query()->where('is_automatic', true)->whereNull('deactivated_at');

        if (OwnerScopeConfigFactory::fromConfig('customers.owner')->enabled) {
            $query = OwnerUiScope::apply($query, includeGlobal: false);
        }

        $segments = $query->get();

        if ($segments->isEmpty()) {
            return;
        }

        foreach ($segments as $segment) {
            Gate::forUser($user)->authorize('rebuild', $segment);
        }

        Artisan::queue('customers:rebuild-segments', $this->ownerCommandOptions());

        Notification::make()
            ->title('All automatic segment rebuilds initiated')
            ->success()
            ->send();
    }

    /**
     * Owner tuple options so the queued command rebuilds the same scope the
     * admin user sees. Queued commands run outside the request, so the owner
     * context does not propagate implicitly.
     *
     * @return array<string, string>
     */
    private function ownerCommandOptions(): array
    {
        if (! OwnerScopeConfigFactory::fromConfig('customers.owner')->enabled) {
            return [];
        }

        $owner = OwnerUiScope::resolveOwner(self::segmentModelClass());

        if ($owner === null) {
            return [];
        }

        return [
            '--owner-type' => $owner->getMorphClass(),
            '--owner-id' => (string) $owner->getKey(),
        ];
    }

    /**
     * @return class-string<Model>
     */
    private static function segmentModelClass(): string
    {
        return ModelClassGuard::assertModelClass(app(SegmentationApi::class)->segmentModelClass());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('rebuild_all')
                ->label('Rebuild All Automatic')
                ->icon('heroicon-o-arrow-path')
                ->action('rebuildAllSegments')
                ->requiresConfirmation(),
        ];
    }
}
