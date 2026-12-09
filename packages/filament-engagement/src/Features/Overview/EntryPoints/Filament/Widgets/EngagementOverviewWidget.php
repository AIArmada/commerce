<?php

declare(strict_types=1);

namespace AIArmada\FilamentEngagement\Features\Overview\EntryPoints\Filament\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Engagement\Features\Interactions\Api\InteractionsApi;
use AIArmada\Engagement\Features\Reminders\Api\RemindersApi;
use AIArmada\Engagement\Features\Subscriptions\Api\SubscriptionsApi;
use AIArmada\FilamentEngagement\Features\Interactions\Api\BookmarkResourceAccess;
use AIArmada\FilamentEngagement\Features\Interactions\Api\FollowResourceAccess;
use AIArmada\FilamentEngagement\Features\Interactions\Api\ResponseResourceAccess;
use AIArmada\FilamentEngagement\Features\Reminders\Api\ReminderResourceAccess;
use AIArmada\FilamentEngagement\Features\Subscriptions\Api\SubscriptionResourceAccess;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class EngagementOverviewWidget extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return app(BookmarkResourceAccess::class)->canViewAny()
            && app(FollowResourceAccess::class)->canViewAny()
            && app(ResponseResourceAccess::class)->canViewAny()
            && app(ReminderResourceAccess::class)->canViewAny()
            && app(SubscriptionResourceAccess::class)->canViewAny();
    }

    private const int CACHE_TTL_SECONDS = 30;

    protected static ?int $sort = 1;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $owner = OwnerUiScope::resolveOwner(app(InteractionsApi::class)->followModelClass());
        $totals = OwnerCache::remember(
            $owner,
            'filament-engagement.overview.stats',
            self::CACHE_TTL_SECONDS,
            static fn (): array => [
                'follows' => app(InteractionsApi::class)->activeFollowCount(),
                'bookmarks' => app(InteractionsApi::class)->activeBookmarkCount(),
                'responses' => app(InteractionsApi::class)->activeResponseCount(),
                'subscriptions' => app(SubscriptionsApi::class)->activeSubscriptionCount(),
                'reminders' => app(RemindersApi::class)->dueReminderCount(),
            ],
        );

        /** @var array{follows: int, bookmarks: int, responses: int, subscriptions: int, reminders: int} $totals */

        return [
            Stat::make('Active Follows', $totals['follows'])
                ->description('Total active follows')
                ->descriptionIcon('heroicon-o-heart')
                ->color('success'),
            Stat::make('Active Bookmarks', $totals['bookmarks'])
                ->description('Total active bookmarks')
                ->descriptionIcon('heroicon-o-bookmark')
                ->color('info'),
            Stat::make('Active Responses', $totals['responses'])
                ->description('Total active responses')
                ->descriptionIcon('heroicon-o-hand-thumb-up')
                ->color('warning'),
            Stat::make('Active Subscriptions', $totals['subscriptions'])
                ->description('Total active subscriptions')
                ->descriptionIcon('heroicon-o-bell')
                ->color('gray'),
            Stat::make('Due Reminders', $totals['reminders'])
                ->description('Reminders waiting to be sent')
                ->descriptionIcon('heroicon-o-clock')
                ->color('danger'),
        ];
    }
}
