<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

enum InvoiceStatus: string
{
    case Paid = 'paid';
    case Open = 'open';
    case Draft = 'draft';
    case Void = 'void';
    case Uncollectible = 'uncollectible';

    public function color(): string
    {
        return match ($this) {
            self::Paid => 'success',
            self::Open => 'warning',
            self::Draft => 'gray',
            self::Void => 'danger',
            self::Uncollectible => 'danger',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Paid => 'heroicon-o-check-circle',
            self::Open => 'heroicon-o-clock',
            self::Draft => 'heroicon-o-pencil',
            self::Void => 'heroicon-o-x-circle',
            self::Uncollectible => 'heroicon-o-exclamation-circle',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Paid => self::translated('paid', 'Paid'),
            self::Open => self::translated('open', 'Open'),
            self::Draft => self::translated('draft', 'Draft'),
            self::Void => self::translated('void', 'Void'),
            self::Uncollectible => self::translated('uncollectible', 'Uncollectible'),
        };
    }

    private static function translated(string $key, string $fallback): string
    {
        $translation = __('cashier::invoices.status.' . $key);

        return $translation === 'cashier::invoices.status.' . $key ? $fallback : $translation;
    }
}
