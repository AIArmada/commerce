<?php

declare(strict_types=1);

namespace AIArmada\FilamentVouchers\Widgets;

use AIArmada\Cart\Runtime\CartInstanceManager;
use AIArmada\CommerceSupport\Filament\Concerns\VerifiesRecordOwnerContext;
use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\FilamentVouchers\Support\CartSnapshotAccess;
use AIArmada\FilamentVouchers\Support\MoneyHelper;
use AIArmada\Vouchers\Conditions\VoucherCondition;
use AIArmada\Vouchers\Data\VoucherData;
use AIArmada\Vouchers\Data\VoucherType;
use AIArmada\Vouchers\Exceptions\VoucherException;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherApplicator;
use AIArmada\Vouchers\Features\CartIntegration\Api\CartVoucherConditions;
use AIArmada\Vouchers\Features\Lifecycle\Api\LifecycleApi;
use AIArmada\Vouchers\Services\VoucherDiscountCalculator;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Locked;
use Throwable;

#[Lazy]
final class VoucherSuggestionsWidget extends Widget
{
    public static function canView(): bool
    {
        $snapshotClass = CartSnapshotAccess::snapshotModelClass();

        if (Gate::getPolicyFor($snapshotClass) !== null) {
            return Gate::allows('viewAny', $snapshotClass);
        }

        return FilamentPermission::hasAbility('voucher.apply');
    }

    use VerifiesRecordOwnerContext;

    #[Locked]
    public ?Model $record = null;

    /** @var view-string */
    protected string $view = 'filament-vouchers::widgets.voucher-suggestions';

    protected int | string | array $columnSpan = 'full';

    /**
     * Get eligible voucher suggestions for this cart
     *
     * @return Collection<int, array{voucher: VoucherData, potential_savings: int<1, max>, savings_text: string, recommendation: string}>
     */
    public function getEligibleVouchers(): Collection
    {
        $record = $this->record;
        $snapshotClass = CartSnapshotAccess::snapshotModelClass();

        if (! $record instanceof $snapshotClass) {
            return collect();
        }

        if (! CartSnapshotAccess::canApply($record) || ! CartSnapshotAccess::allows($record)) {
            return collect();
        }

        try {
            $cartTotal = (int) $record->getAttribute('subtotal');
            $cartCurrency = (string) $record->getAttribute('currency');

            $candidates = app(LifecycleApi::class)->suggestionCandidates($cartCurrency);
            $appliedCodes = $this->appliedVoucherCodes();

            $suggestions = collect($candidates)
                ->filter(static fn (VoucherData $voucher): bool => ! ($voucher->minCartValue !== null && $voucher->minCartValue > 0 && $cartTotal < $voucher->minCartValue)
                    && ! in_array($voucher->code, $appliedCodes, true))
                ->map(function (VoucherData $voucher) use ($cartTotal, $cartCurrency): array {
                    $potentialSavings = $this->calculatePotentialSavings($voucher, $cartTotal);
                    $savingsText = MoneyHelper::formatMoney($potentialSavings, $cartCurrency);

                    return [
                        'voucher' => $voucher,
                        'potential_savings' => $potentialSavings,
                        'savings_text' => $savingsText,
                        'recommendation' => $this->generateRecommendation($voucher, $cartTotal, $potentialSavings),
                    ];
                })
                ->filter(static fn (array $suggestion): bool => $suggestion['potential_savings'] > 0)
                ->sortByDesc('potential_savings')
                ->take(5);

            return $suggestions;
        } catch (Throwable $exception) {
            Log::error('Failed to load voucher suggestions', [
                'cart_id' => $record->getKey(),
                'error' => $exception->getMessage(),
            ]);

            return collect();
        }
    }

    public function applySuggestion(string $voucherId): void
    {
        $record = $this->record;
        $snapshotClass = CartSnapshotAccess::snapshotModelClass();

        abort_unless($record instanceof $snapshotClass && CartSnapshotAccess::canApply($record), 403);

        if (! CartSnapshotAccess::allows($record)) {
            Notification::make()
                ->warning()
                ->title('Not Authorized')
                ->body('You cannot modify this cart.')
                ->icon(Heroicon::OutlinedExclamationCircle)
                ->send();

            return;
        }

        try {
            $voucher = $this->resolveVoucherForSuggestion($voucherId);

            if ($voucher === null) {
                Notification::make()
                    ->danger()
                    ->title('Cannot Apply Voucher')
                    ->body('The selected voucher is no longer available.')
                    ->send();

                return;
            }

            $cartInstance = app(CartInstanceManager::class)->resolveForSnapshot(CartSnapshotAccess::snapshotData($record));

            app(CartVoucherApplicator::class)->handle($cartInstance, $voucher->code, expectedVoucherId: $voucher->id);

            Notification::make()
                ->success()
                ->title('Voucher Applied!')
                ->body("Voucher '{$voucher->code}' has been applied.")
                ->icon(Heroicon::OutlinedCheckCircle)
                ->send();

            $this->dispatch('$refresh');

        } catch (VoucherException $exception) {
            Notification::make()
                ->danger()
                ->title('Cannot Apply Voucher')
                ->body($exception->getMessage())
                ->send();
        } catch (Throwable $exception) {
            Notification::make()
                ->danger()
                ->title('Error')
                ->body('Failed to apply voucher. Please try again.')
                ->send();

            Log::error('Failed to apply suggested voucher', [
                'voucher_id' => $voucherId,
                'cart_id' => $record->getKey(),
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return list<string>
     */
    private function appliedVoucherCodes(): array
    {
        $record = $this->record;

        if ($record === null) {
            return [];
        }

        try {
            $cartInstance = app(CartInstanceManager::class)->resolveForSnapshot(CartSnapshotAccess::snapshotData($record));

            $codes = [];

            foreach (app(CartVoucherConditions::class)->forCart($cartInstance) as $condition) {
                if ($condition instanceof VoucherCondition) {
                    $codes[] = $condition->getVoucher()->code;
                }
            }

            return array_values(array_filter($codes, static fn (string $code): bool => $code !== ''));
        } catch (Throwable) {
            return [];
        }
    }

    private function resolveVoucherForSuggestion(string $voucherId): ?VoucherData
    {
        if (! Str::isUuid($voucherId)) {
            return null;
        }

        return app(LifecycleApi::class)->resolveSuggestionVoucher($voucherId);
    }

    protected function calculatePotentialSavings(VoucherData $voucher, int $cartTotal): int
    {
        $savings = app(VoucherDiscountCalculator::class)->calculate($voucher, $cartTotal);

        if ($voucher->maxDiscount !== null && $savings > $voucher->maxDiscount) {
            $savings = $voucher->maxDiscount;
        }

        return max(0, $savings);
    }

    protected function generateRecommendation(VoucherData $voucher, int $cartTotal, int $potentialSavings): string
    {
        if ($voucher->type === VoucherType::FreeShipping) {
            return 'Get free shipping on this order';
        }

        $savingsPercentage = $cartTotal > 0 ? round(($potentialSavings / $cartTotal) * 100, 1) : 0;

        if ($savingsPercentage >= 20) {
            return "Save {$savingsPercentage}% on your order!";
        }

        if ($voucher->expiresAt !== null) {
            $expiresAt = CarbonImmutable::createFromInterface($voucher->expiresAt);

            if ($expiresAt->isFuture()) {
                $daysRemaining = (int) ceil(CarbonImmutable::now()->diffInDays($expiresAt, false));

                if ($daysRemaining <= 3) {
                    return 'Expires in ' . $daysRemaining . ' ' . ($daysRemaining === 1 ? 'day' : 'days') . '!';
                }
            }
        }

        if ($voucher->usageLimit !== null) {
            $remaining = app(LifecycleApi::class)->remainingUses($voucher->id);
            if ($remaining && $remaining <= 10) {
                return "Only {$remaining} uses left!";
            }
        }

        return 'Apply now to save on your order';
    }
}
