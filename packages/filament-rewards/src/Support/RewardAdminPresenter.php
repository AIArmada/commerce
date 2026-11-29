<?php

declare(strict_types=1);

namespace AIArmada\FilamentRewards\Support;

use AIArmada\Rewards\Data\RewardComponent;
use AIArmada\Rewards\Data\RewardProgramStatus;
use AIArmada\Rewards\Data\RewardVerificationLevel;
use AIArmada\Rewards\Enums\RewardAppealStatus;
use AIArmada\Rewards\Enums\RewardAwardStatus;
use AIArmada\Rewards\Enums\RewardProgramMode;
use AIArmada\Rewards\Support\RewardRuleValidator;
use BackedEnum;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Staff admin labels, colors, options, and decision gating for rewards.
 */
final class RewardAdminPresenter
{
    /**
     * @return array<string, string>
     */
    public static function programStatusOptions(): array
    {
        return [
            RewardProgramStatus::Draft->value => 'Draft',
            RewardProgramStatus::Ready->value => 'Ready',
            RewardProgramStatus::Active->value => 'Active',
            RewardProgramStatus::Paused->value => 'Paused',
            RewardProgramStatus::Closed->value => 'Closed',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function programModeOptions(): array
    {
        return [
            RewardProgramMode::Recognition->value => 'Recognition',
            RewardProgramMode::Points->value => 'Points',
            RewardProgramMode::Badges->value => 'Badges',
            RewardProgramMode::Cash->value => 'Cash',
            RewardProgramMode::Benefit->value => 'Benefit',
            RewardProgramMode::Combined->value => 'Combined',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function awardStatusOptions(): array
    {
        return [
            RewardAwardStatus::Held->value => 'Held',
            RewardAwardStatus::PendingReview->value => 'Pending review',
            RewardAwardStatus::Approved->value => 'Approved',
            RewardAwardStatus::Rejected->value => 'Rejected',
            RewardAwardStatus::Fulfilled->value => 'Fulfilled',
            RewardAwardStatus::Reversed->value => 'Reversed',
            RewardAwardStatus::Corrected->value => 'Corrected',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function componentOptions(): array
    {
        return [
            RewardComponent::Recognition->value => 'Recognition',
            RewardComponent::Points->value => 'Points',
            RewardComponent::Badge->value => 'Badge',
            RewardComponent::Cash->value => 'Cash',
            RewardComponent::Benefit->value => 'Benefit',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function appealStatusOptions(): array
    {
        return [
            RewardAppealStatus::Open->value => 'Open',
            RewardAppealStatus::InReview->value => 'In review',
            RewardAppealStatus::Upheld->value => 'Upheld',
            RewardAppealStatus::Overturned->value => 'Overturned',
            RewardAppealStatus::Closed->value => 'Closed',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function outcomeOptions(): array
    {
        $options = [];

        foreach (RewardRuleValidator::outcomes() as $outcome) {
            $options[$outcome] = $outcome;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public static function verificationOptions(): array
    {
        return [
            RewardVerificationLevel::Unverified->value => 'Unverified',
            RewardVerificationLevel::Accepted->value => 'Accepted',
            RewardVerificationLevel::StaffVerified->value => 'Staff verified',
            RewardVerificationLevel::ModeratedApproved->value => 'Moderation approved',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function currencyOptions(): array
    {
        $options = [];

        foreach (RewardRuleValidator::currencies() as $currency) {
            $options[$currency] = $currency;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public static function capScopeOptions(): array
    {
        $options = [];

        foreach (RewardRuleValidator::capScopes() as $scope) {
            $options[$scope] = $scope;
        }

        return $options;
    }

    /**
     * @return array<string, string>
     */
    public static function payeeMethodOptions(): array
    {
        $labels = [
            'manual' => 'Manual / bank handoff',
            'bank_transfer' => 'Bank transfer',
            'check' => 'Check',
            'wire' => 'Wire',
            'stripe_connect' => 'Stripe Connect',
            'paypal' => 'PayPal',
        ];

        $methods = config('rewards.payouts.methods', ['manual']);
        $methods = is_array($methods) ? $methods : ['manual'];
        $options = [];

        foreach ($methods as $method) {
            if (! is_string($method) || $method === '') {
                continue;
            }

            $options[$method] = $labels[$method] ?? ucfirst(str_replace('_', ' ', $method));
        }

        return $options;
    }

    public static function statusColor(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? (string) $state->value : (string) $state;

        return match ($value) {
            'active', 'approved', 'fulfilled', 'granted' => 'success',
            'held', 'pending_review', 'open', 'in_review', 'ready', 'submitting', 'confirming', 'cancelling', 'cancel_confirmed', 'reconciling' => 'warning',
            'rejected', 'reversed', 'cancelled' => 'danger',
            default => 'gray',
        };
    }

    public static function statusLabel(mixed $state): string
    {
        $value = $state instanceof BackedEnum ? (string) $state->value : (string) $state;

        return self::programStatusOptions()[$value]
            ?? self::awardStatusOptions()[$value]
            ?? self::appealStatusOptions()[$value]
            ?? ucfirst(str_replace('_', ' ', $value));
    }

    public static function staffActor(): ?Authenticatable
    {
        $user = self::authenticatedUser();

        if (! $user instanceof Authenticatable) {
            return null;
        }

        $id = $user->getAuthIdentifier();

        if ((! is_string($id) && ! is_int($id)) || mb_trim((string) $id) === '') {
            return null;
        }

        if (method_exists($user, 'hasAnyRole')) {
            $roles = config('filament-rewards.staff_roles', ['super_admin', 'admin']);

            return $user->hasAnyRole(is_array($roles) ? $roles : ['super_admin', 'admin']) ? $user : null;
        }

        return $user instanceof Authorizable && Gate::forUser($user)->allows('reward-staff') ? $user : null;
    }

    public static function staffRole(): string
    {
        $user = self::authenticatedUser();

        if ($user instanceof Authenticatable && method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
            return 'admin';
        }

        return 'staff';
    }

    public static function canStewardFraud(): bool
    {
        $user = self::staffActor();

        return $user instanceof Authorizable && Gate::forUser($user)->allows('reward-fraud-steward');
    }

    public static function canDecideAward(mixed $award, string $ability): bool
    {
        $user = self::staffActor();

        return $user instanceof Authorizable && Gate::forUser($user)->allows($ability, $award);
    }

    private static function authenticatedUser(): ?Authenticatable
    {
        return Filament::getCurrentPanel() !== null
            ? Filament::auth()->user()
            : auth()->user();
    }

    public static function canOperatePayout(mixed $request, string $ability): bool
    {
        $user = self::staffActor();

        return $user instanceof Authorizable && Gate::forUser($user)->allows($ability, $request);
    }

    public static function recipientLabel(string $recipientType, string $recipientId): string
    {
        return app(RewardAdminLookupCache::class)->recipientLabel($recipientType, $recipientId);
    }

    public static function recipientLabelFor(Model $record, string $relation = 'recipient'): string
    {
        $recipientId = (string) ($record->getAttribute('recipient_id') ?? '');

        if ($record->relationLoaded($relation)) {
            $recipient = $record->getRelation($relation);

            if ($recipient instanceof Model) {
                return app(RewardAdminLookupCache::class)->labelForModel($recipient, $recipientId);
            }
        }

        return self::recipientLabel((string) $record->getAttribute('recipient_type'), $recipientId);
    }

    public static function awardRecipientLabel(string $awardId, string $fallback = ''): string
    {
        return app(RewardAdminLookupCache::class)->awardRecipientLabel($awardId, $fallback);
    }

    public static function projectedRecipientLabel(Model $record, string $fallback = ''): string
    {
        $projected = $record->getAttribute('recipient_label');

        if (is_string($projected) && $projected !== '') {
            return $projected;
        }

        $label = self::recipientLabelFor($record);

        return $label !== '' ? $label : $fallback;
    }
}
