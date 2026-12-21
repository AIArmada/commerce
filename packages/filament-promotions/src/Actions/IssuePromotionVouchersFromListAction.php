<?php

declare(strict_types=1);

namespace AIArmada\FilamentPromotions\Actions;

use AIArmada\CommerceSupport\Authorization\FilamentGate;
use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Actions\IssueVouchersFromPromotion;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class IssuePromotionVouchersFromListAction extends Action
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Issue Vouchers');
        $this->icon(Heroicon::OutlinedTicket);
        $this->color('primary');
        $this->modalHeading('Issue vouchers from a promotion');
        $this->modalDescription('Select a promotion and generate one-time vouchers without leaving the list page.');
        $this->visible(static fn (): bool => Promotion::supportsIssuedVoucherTracking());
        $this->authorize(static fn (): bool => FilamentGate::allows('updateAny', Promotion::class) && FilamentGate::allows('create', Voucher::class));
        $this->form([
            Select::make('promotion_id')
                ->label('Promotion')
                ->options(static fn (): array => self::promotionOptions())
                ->searchable()
                ->native(false)
                ->required(),

            TextInput::make('count')
                ->label('Voucher Count')
                ->numeric()
                ->minValue(1)
                ->maxValue(100)
                ->required()
                ->default(1),

            TextInput::make('code_prefix')
                ->label('Code Prefix')
                ->maxLength(40)
                ->helperText('Optional override for generated voucher codes.'),
        ]);
        $this->action(function (array $data): void {
            try {
                $promotion = $this->resolvePromotion($data['promotion_id'] ?? null);
                $count = self::clampIssueCount($data['count'] ?? 1);
                $codePrefix = $this->normalizeCodePrefix($data['code_prefix'] ?? null);

                $issued = IssueVouchersFromPromotion::run($promotion, $count, $codePrefix);

                Notification::make()
                    ->title('Vouchers issued')
                    ->body('Issued ' . $issued->count() . ' vouchers from promotion ' . $promotion->name . '.')
                    ->success()
                    ->send();
            } catch (Throwable $throwable) {
                report($throwable);

                Notification::make()
                    ->title('Unable to issue vouchers')
                    ->body('The vouchers could not be issued. The error was logged for review.')
                    ->danger()
                    ->send();
            }
        });
    }

    public static function getDefaultName(): string
    {
        return 'issue_vouchers';
    }

    /**
     * Server-side guard mirroring the form's 1-100 range so crafted
     * requests cannot mass-create vouchers past the UI cap.
     */
    public static function clampIssueCount(mixed $value): int
    {
        if (! is_int($value) && (! is_string($value) || preg_match('/^-?[0-9]+$/D', $value) !== 1)) {
            throw ValidationException::withMessages(['count' => 'Enter a whole voucher count.']);
        }

        return min(max(1, (int) $value), 100);
    }

    /**
     * @return array<string, string>
     */
    private static function promotionOptions(): array
    {
        return OwnerUiScope::apply(Promotion::query(), includeGlobal: false)
            ->orderBy('name')
            ->limit(200)
            ->get(['id', 'name', 'code'])
            ->mapWithKeys(static fn (Promotion $promotion): array => [
                (string) $promotion->getKey() => self::promotionLabel($promotion),
            ])
            ->all();
    }

    private static function promotionLabel(Promotion $promotion): string
    {
        if (is_string($promotion->code) && $promotion->code !== '') {
            return $promotion->name . ' (' . $promotion->code . ')';
        }

        return $promotion->name;
    }

    private function resolvePromotion(mixed $promotionId): Promotion
    {
        if (! is_string($promotionId) || ! Str::isUuid($promotionId)) {
            throw (new ModelNotFoundException)->setModel(Promotion::class);
        }

        if (! OwnerScopeConfigFactory::forModelClass(Promotion::class)->enabled) {
            $promotion = Promotion::query()->find($promotionId);

            if (! $promotion instanceof Promotion) {
                throw (new ModelNotFoundException)->setModel(Promotion::class, [$promotionId]);
            }

            return $promotion;
        }

        /** @var Promotion $promotion */
        $promotion = OwnerWriteGuard::findOrFailForOwner(
            Promotion::class,
            $promotionId,
            includeGlobal: false,
            message: 'Promotion is not accessible in the current owner scope.',
        );

        return $promotion;
    }

    private function normalizeCodePrefix(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) || mb_strlen($value) > 40) {
            throw ValidationException::withMessages(['code_prefix' => 'Enter a code prefix of at most 40 characters.']);
        }

        $normalized = mb_trim($value);

        return $normalized !== '' ? $normalized : null;
    }
}
