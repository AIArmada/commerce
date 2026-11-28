<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages;

use AIArmada\Cashier\Queries\OwnerSubscriptionsQuery;
use AIArmada\Cashier\Support\GatewayDetector;
use AIArmada\Cashier\Support\SubscriptionStatus;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\UnifiedSubscriptionRecord;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

final class ListSubscriptions extends ListRecords
{
    protected static string $resource = UnifiedSubscriptionResource::class;

    /**
     * @var Collection<int, UnifiedSubscription>|null
     */
    protected ?Collection $allSubscriptions = null;

    protected function makeTable(): Table
    {
        $table = parent::makeTable();

        return $table
            ->records(fn (?array $filters, ?string $search, array $sort): array => $this->recordsForTable($filters ?? [], $search, $sort))
            ->paginated(false)
            ->recordUrl(fn (UnifiedSubscriptionRecord $record): string => UnifiedSubscriptionResource::getUrl('view', ['record' => $record]))
            ->defaultSort('createdAt', 'desc');
    }

    public function getTableRecordKey(Model | array | UnifiedSubscription $record): string
    {
        if (is_array($record)) {
            return ($record['gateway'] ?? 'unknown') . '-' . ($record['id'] ?? 'unknown');
        }

        if ($record instanceof UnifiedSubscription) {
            return $record->gateway . '-' . $record->id;
        }

        return parent::getTableRecordKey($record);
    }

    public function getTabs(): array
    {
        $detector = app(GatewayDetector::class);
        $gateways = $detector->availableGateways();

        $tabs = [
            'all' => Tab::make(__('filament-cashier::subscriptions.tabs.all'))
                ->badge(fn () => $this->getAllSubscriptions()->count()),
        ];

        foreach ($gateways as $gateway) {
            $tabs[$gateway] = Tab::make($detector->getLabel($gateway))
                ->badge(fn () => $this->getAllSubscriptions()->filter(fn (UnifiedSubscription $subscription): bool => $subscription->gateway === $gateway)->count())
                ->badgeColor($detector->getColor($gateway))
                ->icon($detector->getIcon($gateway));
        }

        $tabs['active'] = Tab::make(__('filament-cashier::subscriptions.tabs.active'))
            ->badge(fn () => $this->getAllSubscriptions()->filter(fn (UnifiedSubscription $sub) => $this->isActive($sub))->count())
            ->badgeColor('success');

        $tabs['issues'] = Tab::make(__('filament-cashier::subscriptions.tabs.issues'))
            ->badge(fn () => $this->getAllSubscriptions()->filter(fn (UnifiedSubscription $sub) => $this->isAttentionRequired($this->getStatus($sub)))->count())
            ->badgeColor('danger')
            ->icon('heroicon-o-exclamation-triangle');

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * Get all subscriptions across all gateways in the current owner scope.
     *
     * @return Collection<int, UnifiedSubscription>
     */
    protected function getAllSubscriptions(): Collection
    {
        if ($this->allSubscriptions !== null) {
            return $this->allSubscriptions;
        }

        $user = auth()->user();

        if (! $user instanceof Model) {
            $this->allSubscriptions = collect();

            return $this->allSubscriptions;
        }

        $this->allSubscriptions = app(OwnerSubscriptionsQuery::class)->all(100, $user);

        return $this->allSubscriptions;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array{0: string|null, 1: string|null}  $sort
     * @return array<int, UnifiedSubscriptionRecord>
     */
    protected function recordsForTable(array $filters, ?string $search, array $sort): array
    {
        $subscriptions = $this->getFilteredSubscriptions($filters);
        $search = is_string($search) ? mb_trim(mb_strtolower($search)) : '';

        if ($search !== '') {
            $subscriptions = $subscriptions->filter(fn (UnifiedSubscription $subscription): bool => str_contains(
                mb_strtolower(implode(' ', [
                    $subscription->userId,
                    $subscription->gateway,
                    $subscription->type,
                    $subscription->planId,
                ])),
                $search,
            ));
        }

        [$sortColumn, $sortDirection] = [$sort[0] ?? null, $sort[1] ?? null];

        if (is_string($sortColumn) && in_array($sortColumn, ['createdAt', 'userId', 'type', 'planId'], true)) {
            $subscriptions = $sortDirection === 'desc'
                ? $subscriptions->sortByDesc(fn (UnifiedSubscription $subscription): mixed => $subscription->{$sortColumn})
                : $subscriptions->sortBy(fn (UnifiedSubscription $subscription): mixed => $subscription->{$sortColumn});
        }

        return $subscriptions
            ->values()
            ->map(fn (UnifiedSubscription $subscription): UnifiedSubscriptionRecord => UnifiedSubscriptionRecord::fromUnified($subscription))
            ->all();
    }

    /**
     * Filter subscriptions based on active tab and filters.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, UnifiedSubscription>
     */
    protected function getFilteredSubscriptions(array $filters = []): Collection
    {
        $subscriptions = $this->getAllSubscriptions();
        $activeTab = $this->activeTab;

        // Tab filtering
        if ($activeTab && ! in_array($activeTab, ['all', 'active', 'issues'])) {
            $subscriptions = $subscriptions->filter(fn (UnifiedSubscription $subscription): bool => $subscription->gateway === $activeTab);
        } elseif ($activeTab === 'active') {
            $subscriptions = $subscriptions->filter(fn (UnifiedSubscription $sub) => $this->isActive($sub));
        } elseif ($activeTab === 'issues') {
            $subscriptions = $subscriptions->filter(fn (UnifiedSubscription $sub) => $this->isAttentionRequired($this->getStatus($sub)));
        }

        $gateway = $filters['gateway']['value'] ?? null;

        if (is_string($gateway) && $gateway !== '') {
            $subscriptions = $subscriptions->filter(fn (UnifiedSubscription $subscription): bool => $subscription->gateway === $gateway);
        }

        $status = $filters['status']['value'] ?? null;

        if (is_string($status) && $status !== '') {
            $subscriptions = $subscriptions->filter(
                fn (UnifiedSubscription $sub) => $this->getStatus($sub)->value === $status
            );
        }

        return $subscriptions->values();
    }

    protected function isAttentionRequired(SubscriptionStatus $status): bool
    {
        return in_array($status, [SubscriptionStatus::PastDue, SubscriptionStatus::Incomplete], true);
    }

    protected function isActive(UnifiedSubscription $record): bool
    {
        return $this->getStatus($record)->isActive();
    }

    protected function getStatus(UnifiedSubscription $record): SubscriptionStatus
    {
        return $record->status;
    }
}
