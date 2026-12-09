<?php

declare(strict_types=1);

namespace AIArmada\FilamentPromotions\Actions;

use AIArmada\CommerceSupport\Support\FilamentPermission;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Promotions\Actions\IssueVouchersFromPromotion;
use AIArmada\Promotions\Models\Promotion;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final readonly class IssuePromotionVouchersAction
{
    public static function make(?string $name = null): Action
    {
        $action = Action::make($name ?? self::getDefaultName());

        $action->label('Issue Vouchers');
        $action->icon(Heroicon::OutlinedTicket);
        $action->color('primary');
        $action->modalHeading('Issue vouchers from promotion');
        $action->modalDescription('Create one-time-use vouchers from this promotion for targeted distribution or recovery campaigns.');
        $action->visible(static fn (): bool => Promotion::supportsIssuedVoucherTracking());
        $action->authorize(static fn (): bool => FilamentPermission::hasAbility('promotion.update') && FilamentPermission::hasAbility('voucher.create'));
        $action->form([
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
                ->default(static function (Promotion $record): string {
                    $seed = $record->code ?? $record->name;

                    return mb_substr(Str::upper(Str::slug($seed, '-')), 0, 40);
                })
                ->helperText('Optional prefix for generated voucher codes.'),
        ]);
        $action->action(static function (Promotion $record, array $data): void {
            try {
                $promotion = self::resolvePromotion($record);
                $count = self::clampIssueCount($data['count'] ?? 1);
                $codePrefix = self::normalizeCodePrefix($data['code_prefix'] ?? null);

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

        return $action;
    }

    public static function getDefaultName(): string
    {
        return 'issue_vouchers';
    }

    public static function clampIssueCount(mixed $value): int
    {
        if (! is_int($value) && (! is_string($value) || preg_match('/^-?[0-9]+$/D', $value) !== 1)) {
            throw ValidationException::withMessages(['count' => 'Enter a whole voucher count.']);
        }

        return min(max(1, (int) $value), 100);
    }

    private static function resolvePromotion(Promotion $record): Promotion
    {
        if (! $record->exists || ! Str::isUuid((string) $record->getKey())) {
            throw ValidationException::withMessages(['promotion' => 'Select an existing promotion.']);
        }

        if (! OwnerScopeConfigFactory::forModelClass(Promotion::class)->enabled) {
            return $record;
        }

        /** @var Promotion $promotion */
        $promotion = OwnerWriteGuard::findOrFailForOwner(
            Promotion::class,
            (string) $record->getKey(),
            includeGlobal: false,
            message: 'Promotion is not accessible in the current owner scope.',
        );

        return $promotion;
    }

    private static function normalizeCodePrefix(mixed $value): ?string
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
