<?php

declare(strict_types=1);

namespace AIArmada\Cashier\Support;

enum SubscriptionStatus: string
{
    case Active = 'active';
    case OnTrial = 'trialing';
    case PastDue = 'past_due';
    case Canceled = 'canceled';
    case OnGracePeriod = 'grace_period';
    case Paused = 'paused';
    case Incomplete = 'incomplete';
    case Expired = 'expired';
    case Unpaid = 'unpaid';
    case Unknown = 'unknown';

    public function color(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::OnTrial => 'warning',
            self::PastDue => 'danger',
            self::Canceled => 'danger',
            self::OnGracePeriod => 'info',
            self::Paused => 'gray',
            self::Incomplete => 'warning',
            self::Expired => 'gray',
            self::Unpaid => 'danger',
            self::Unknown => 'gray',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::Active => 'heroicon-o-check-circle',
            self::OnTrial => 'heroicon-o-clock',
            self::PastDue => 'heroicon-o-exclamation-circle',
            self::Canceled => 'heroicon-o-x-circle',
            self::OnGracePeriod => 'heroicon-o-pause-circle',
            self::Paused => 'heroicon-o-pause',
            self::Incomplete => 'heroicon-o-question-mark-circle',
            self::Expired => 'heroicon-o-archive-box-x-mark',
            self::Unpaid => 'heroicon-o-banknotes',
            self::Unknown => 'heroicon-o-question-mark-circle',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Active => self::translated('active', 'Active'),
            self::OnTrial => self::translated('on_trial', 'On Trial'),
            self::PastDue => self::translated('past_due', 'Past Due'),
            self::Canceled => self::translated('canceled', 'Canceled'),
            self::OnGracePeriod => self::translated('grace_period', 'Grace Period'),
            self::Paused => self::translated('paused', 'Paused'),
            self::Incomplete => self::translated('incomplete', 'Incomplete'),
            self::Expired => self::translated('expired', 'Expired'),
            self::Unpaid => self::translated('unpaid', 'Unpaid'),
            self::Unknown => self::translated('unknown', 'Unknown'),
        };
    }

    private static function translated(string $key, string $fallback): string
    {
        $translation = __('cashier::subscriptions.status.' . $key);

        return $translation === 'cashier::subscriptions.status.' . $key ? $fallback : $translation;
    }

    public function isCancelable(): bool
    {
        return in_array($this, [self::Active, self::OnTrial, self::PastDue]);
    }

    public function isResumable(): bool
    {
        return in_array($this, [self::OnGracePeriod, self::Paused]);
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Active, self::OnTrial, self::OnGracePeriod]);
    }
}
