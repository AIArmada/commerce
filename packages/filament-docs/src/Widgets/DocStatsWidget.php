<?php

declare(strict_types=1);

namespace AIArmada\FilamentDocs\Widgets;

use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\MoneyFormatter;
use AIArmada\Docs\Models\Doc;
use AIArmada\Docs\States\DocStatus;
use AIArmada\Docs\States\Draft;
use AIArmada\Docs\States\Overdue;
use AIArmada\Docs\States\Paid;
use AIArmada\Docs\States\Pending;
use AIArmada\Docs\States\Sent;
use AIArmada\FilamentDocs\Queries\DocumentPaymentTotals;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

final class DocStatsWidget extends BaseWidget
{
    public static function canView(): bool
    {
        return \AIArmada\FilamentDocs\Resources\DocResource::canViewAny();
    }

    protected function getStats(): array
    {
        /** @var array{total: int, draft: int, pending: int, paid: int, overdue: int, revenue: int, outstanding: int} $data */
        $data = OwnerCache::remember(
            OwnerUiScope::resolveOwner(Doc::class),
            'filament-docs.stats',
            30,
            fn (): array => $this->buildStatsData(),
        );

        $currency = MoneyFormatter::normalizeCurrency((string) config('docs.defaults.currency', 'MYR'));

        return [
            Stat::make('Total Documents', $data['total'])
                ->description('All documents')
                ->descriptionIcon(Heroicon::DocumentText)
                ->color('primary'),

            Stat::make('Draft', $data['draft'])
                ->description('Awaiting finalization')
                ->descriptionIcon(Heroicon::PencilSquare)
                ->color('gray'),

            Stat::make('Pending/Sent', $data['pending'])
                ->description('Awaiting payment')
                ->descriptionIcon(Heroicon::Clock)
                ->color('warning'),

            Stat::make('Paid', $data['paid'])
                ->description(MoneyFormatter::formatMinor($data['revenue'], $currency))
                ->descriptionIcon(Heroicon::CheckCircle)
                ->color('success'),

            Stat::make('Overdue', $data['overdue'])
                ->description(MoneyFormatter::formatMinor($data['outstanding'], $currency) . ' outstanding')
                ->descriptionIcon(Heroicon::ExclamationTriangle)
                ->color($data['overdue'] > 0 ? 'danger' : 'success'),
        ];
    }

    /**
     * @return array{total: int, draft: int, pending: int, paid: int, overdue: int, revenue: int, outstanding: int}
     */
    private function buildStatsData(): array
    {
        $draft = DocStatus::normalize(Draft::class);
        $pending = DocStatus::normalize(Pending::class);
        $sent = DocStatus::normalize(Sent::class);
        $paid = DocStatus::normalize(Paid::class);
        $overdue = DocStatus::normalize(Overdue::class);

        $currency = MoneyFormatter::normalizeCurrency((string) config('docs.defaults.currency', 'MYR'));

        $documents = DocumentPaymentTotals::withPaidMinor(
            OwnerUiScope::apply(Doc::query(), includeGlobal: false)
                ->select(['id', 'status', 'currency', 'total_minor']),
        );

        $row = $documents->getModel()->getConnection()->query()
            ->fromSub($documents->toBase(), 'document_balances')
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as draft_count', [$draft])
            ->selectRaw('SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as pending_count', [$pending, $sent])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as paid_count', [$paid])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as overdue_count', [$overdue])
            ->selectRaw('SUM(CASE WHEN status = ? AND currency = ? THEN total_minor ELSE 0 END) as paid_revenue', [$paid, $currency])
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? AND currency = ? AND total_minor > COALESCE(paid_minor, 0) THEN total_minor - COALESCE(paid_minor, 0) ELSE 0 END), 0) as overdue_revenue', [$overdue, $currency])
            ->first();

        return [
            'total' => (int) ($row->total_count ?? 0),
            'draft' => (int) ($row->draft_count ?? 0),
            'pending' => (int) ($row->pending_count ?? 0),
            'paid' => (int) ($row->paid_count ?? 0),
            'overdue' => (int) ($row->overdue_count ?? 0),
            'revenue' => (int) ($row->paid_revenue ?? 0),
            'outstanding' => (int) ($row->overdue_revenue ?? 0),
        ];
    }

    protected function getColumns(): int
    {
        return 5;
    }
}
