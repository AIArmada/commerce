<?php

declare(strict_types=1);

namespace AIArmada\Cashier;

use AIArmada\Cashier\Contracts\GatewayContract;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;
use Closure;

class Cashier
{
    public static string $customerModel = '';

    public static bool $deactivatePastDue = true;

    public static bool $deactivateIncomplete = true;

    protected static ?Closure $formatCurrencyUsing = null;

    /**
     * @var array{
     *   remembered: bool,
     *   customerModel: string,
     *   deactivatePastDue: bool,
     *   deactivateIncomplete: bool,
     *   formatCurrencyUsing: Closure|null
     * }
     */
    private static array $octaneDefaults = [
        'remembered' => false,
        'customerModel' => '',
        'deactivatePastDue' => true,
        'deactivateIncomplete' => true,
        'formatCurrencyUsing' => null,
    ];

    public static function gateway(?string $gateway = null): GatewayContract
    {
        return app(GatewayManager::class)->gateway($gateway);
    }

    public static function manager(): GatewayManager
    {
        return app(GatewayManager::class);
    }

    public static function useCustomerModel(string $model): void
    {
        static::$customerModel = $model;
        config(['cashier.models.billable' => $model]);
    }

    public static function deactivatePastDue(bool $deactivate = true): void
    {
        static::$deactivatePastDue = $deactivate;

        if (class_exists(\Laravel\Cashier\Cashier::class)) {
            \Laravel\Cashier\Cashier::$deactivatePastDue = $deactivate;
        }
        if (class_exists(\AIArmada\CashierChip\Billing\Cashier::class)) {
            \AIArmada\CashierChip\Billing\Cashier::$deactivatePastDue = $deactivate;
        }
    }

    public static function deactivateIncomplete(bool $deactivate = true): void
    {
        static::$deactivateIncomplete = $deactivate;

        if (class_exists(\Laravel\Cashier\Cashier::class)) {
            \Laravel\Cashier\Cashier::$deactivateIncomplete = $deactivate;
        }
        if (class_exists(\AIArmada\CashierChip\Billing\Cashier::class)) {
            \AIArmada\CashierChip\Billing\Cashier::$deactivateIncomplete = $deactivate;
        }
    }

    public static function formatCurrencyUsing(?Closure $callback): void
    {
        static::$formatCurrencyUsing = $callback;
    }

    public static function rememberOctaneDefaults(): void
    {
        self::$octaneDefaults = [
            'remembered' => true,
            'customerModel' => static::$customerModel,
            'deactivatePastDue' => static::$deactivatePastDue,
            'deactivateIncomplete' => static::$deactivateIncomplete,
            'formatCurrencyUsing' => static::$formatCurrencyUsing,
        ];
    }

    public static function restoreOctaneDefaults(): void
    {
        if (self::$octaneDefaults['remembered'] !== true) {
            return;
        }

        static::useCustomerModel(self::$octaneDefaults['customerModel']);
        static::deactivatePastDue(self::$octaneDefaults['deactivatePastDue']);
        static::deactivateIncomplete(self::$octaneDefaults['deactivateIncomplete']);
        static::formatCurrencyUsing(self::$octaneDefaults['formatCurrencyUsing']);
    }

    public static function formatAmount(int $amount, ?string $currency = null, ?string $locale = null): string
    {
        if (static::$formatCurrencyUsing) {
            return (static::$formatCurrencyUsing)($amount, $currency, $locale);
        }

        $currency = mb_strtoupper($currency ?? config('cashier.currency', 'USD'));
        $locale = $locale ?? config('cashier.locale', config('app.locale', 'en'));

        Money::setLocale($locale);

        return (new Money($amount, new Currency($currency), false))->format();
    }

    public static function defaultCurrency(): string
    {
        return config('cashier.currency', 'USD');
    }

    public static function defaultGateway(): string
    {
        return config('cashier.default', 'stripe');
    }

    /**
     * @return array<string>
     */
    public static function availableGateways(): array
    {
        return app(GatewayManager::class)->supportedGateways();
    }

    /**
     * @return array<string>
     */
    public static function supportedGateways(): array
    {
        return static::availableGateways();
    }
}
