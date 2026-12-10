<?php

declare(strict_types=1);

namespace AIArmada\Commerce\PHPStan\TraitUsageHarness;

use AIArmada\Addressing\Features\AddressLifecycle\Traits\HasAddresses;
use AIArmada\Authz\Features\Authorization\Concerns\HasAuthzScope;
use AIArmada\Authz\Features\Authorization\Models\AuthzScope;
use AIArmada\Cashier\Concerns\Billable as UnifiedBillable;
use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\CashierChip\Billing\Billable;
use AIArmada\CashierChip\Billing\BillableModel;
use AIArmada\CommerceSupport\Features\Reporting\Concerns\HasReports;
use AIArmada\CommerceSupport\Features\UserPreferences\Concerns\HasNotificationPreferences;
use AIArmada\CommerceSupport\Features\UserPreferences\Concerns\HasSavedSearches;
use AIArmada\CommerceSupport\Traits\FormatsMoney;
use AIArmada\CommerceSupport\Traits\HasCommerceTranslations;
use AIArmada\CommerceSupport\Traits\HasLanguages;
use AIArmada\CommerceSupport\Traits\HasPaymentStatus;
use AIArmada\CommerceSupport\Traits\HasWebhookLifecycle;
use AIArmada\CommerceSupport\Traits\OwnerContextJob;
use AIArmada\Communications\Features\Inbox\Traits\HasInbox;
use AIArmada\Communications\Integrations\LaravelAuditing\AuditableCommunication;
use AIArmada\Contacting\Features\ContactMethods\Concerns\HasContactMethods;
use AIArmada\Contacting\Features\SocialProfiles\Concerns\HasSocialProfiles;
use AIArmada\Customers\Features\Identity\Traits\HasCustomerProfile;
use AIArmada\Engagement\Contracts\CanInteract;
use AIArmada\Engagement\Features\Interactions\Concerns\CanBookmark;
use AIArmada\Engagement\Features\Interactions\Concerns\CanFollow;
use AIArmada\Engagement\Features\Interactions\Concerns\CanReact;
use AIArmada\Engagement\Features\Interactions\Concerns\CanRespond;
use AIArmada\Engagement\Features\Interactions\Concerns\CanShare;
use AIArmada\Engagement\Features\Interactions\Concerns\HasBookmarks;
use AIArmada\Engagement\Features\Interactions\Concerns\HasFollowers;
use AIArmada\Engagement\Features\Interactions\Concerns\HasReactions;
use AIArmada\Engagement\Features\Interactions\Concerns\HasResponses;
use AIArmada\Engagement\Features\Interactions\Concerns\HasShares;
use AIArmada\Engagement\Features\Reminders\Concerns\CanSetReminders;
use AIArmada\Engagement\Features\Reminders\Concerns\HasReminders;
use AIArmada\Engagement\Features\Subscriptions\Concerns\CanSubscribe;
use AIArmada\Engagement\Features\Subscriptions\Concerns\HasSubscriptions;
use AIArmada\Feedback\Traits\GivesFeedback;
use AIArmada\Feedback\Traits\ReceivesFeedback;
use AIArmada\FilamentAuthz\Concerns\CanBeImpersonated;
use AIArmada\FilamentAuthz\Concerns\HasPageAuthz;
use AIArmada\FilamentAuthz\Concerns\HasPanelAuthz;
use AIArmada\FilamentAuthz\Concerns\HasWidgetAuthz;
use AIArmada\FilamentCommerceSupport\Concerns\AuditsRelatedStateChanges;
use AIArmada\FilamentSignals\Concerns\TracksSignalsPanel;
use AIArmada\Growth\EntryPoints\Livewire\Concerns\InteractsWithExperimentContext;
use AIArmada\Inventory\Features\Stock\Traits\HasInventory;
use AIArmada\Inventory\Features\Traceability\Traits\HasSerialNumbers;
use AIArmada\Moderation\Traits\HasBlocks;
use AIArmada\Moderation\Traits\HasModerationActions;
use AIArmada\Vouchers\Features\Lifecycle\EntryPoints\Traits\HasVoucherOwnership;
use AIArmada\Vouchers\Features\Lifecycle\EntryPoints\Traits\HasVoucherUsage;
use AIArmada\Vouchers\Features\Wallet\EntryPoints\Traits\HasVoucherWallet;
use Carbon\CarbonInterface;
use Filament\PanelProvider;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Livewire\Component;

abstract class PageHarnessBase
{
    public static function canAccess(): bool
    {
        return true;
    }

    public static function shouldRegisterNavigation(): bool
    {
        return true;
    }
}

abstract class WidgetHarnessBase
{
    public static function canView(): bool
    {
        return true;
    }
}

abstract class PaymentStatusHarness extends Model
{
    use HasPaymentStatus;
}

abstract class FormatsMoneyHarness extends Model
{
    use FormatsMoney;
}

abstract class OwnerContextJobHarness
{
    use OwnerContextJob;

    protected function performJob(): void {}
}

/**
 * @property string $email
 * @property string|null $name
 * @property string|null $phone
 */
abstract class CustomerProfileHarness extends Authenticatable
{
    use HasCustomerProfile;
}

abstract class PanelAuthzHarness extends Authenticatable
{
    use CanBeImpersonated;
    use HasPanelAuthz;
}

/**
 * @property-read AuthzScope|null $authzScope
 */
abstract class AuthzScopeHarness extends Model
{
    use HasAuthzScope;
}

abstract class PageAuthzHarness extends PageHarnessBase
{
    use HasPageAuthz;
}

abstract class WidgetAuthzHarness extends WidgetHarnessBase
{
    use HasWidgetAuthz;
}

abstract class VoucherOwnershipHarness extends Model
{
    use HasVoucherOwnership;
}

abstract class VoucherHolderHarness extends Model
{
    use HasVoucherUsage;
    use HasVoucherWallet;
}

/**
 * @property string $email
 * @property string|null $name
 * @property string|null $phone
 */
abstract class CashierChipBillableHarness extends Authenticatable implements BillableModel
{
    use Billable;
}

/**
 * @property string|null $preferred_gateway
 * @property CarbonInterface|string|null $trial_ends_at
 */
abstract class UnifiedCashierBillableHarness extends Authenticatable implements BillableContract
{
    use UnifiedBillable;
}

abstract class ReportableHarness extends Model
{
    use HasReports;
}

abstract class UserPreferencesHarness extends Authenticatable
{
    use HasNotificationPreferences;
    use HasSavedSearches;
}

abstract class TranslatableHarness extends Model
{
    use HasCommerceTranslations;
}

/**
 * @property list<string>|null $languages
 */
abstract class LanguagesHarness extends Model
{
    use HasLanguages;
}

abstract class WebhookLifecycleHarness extends Model
{
    use HasWebhookLifecycle;
}

abstract class InboxHarness extends Authenticatable
{
    use HasInbox;
}

abstract class AuditableCommunicationHarness extends Model
{
    use AuditableCommunication;
}

abstract class EngagementActorHarness extends Model implements CanInteract
{
    use CanBookmark;
    use CanFollow;
    use CanReact;
    use CanRespond;
    use CanSetReminders;
    use CanShare;
    use CanSubscribe;
}

abstract class EngagementSubjectHarness extends Model
{
    use HasBookmarks;
    use HasFollowers;
    use HasReactions;
    use HasReminders;
    use HasResponses;
    use HasShares;
    use HasSubscriptions;
}

abstract class FeedbackActorHarness extends Model
{
    use GivesFeedback;
}

abstract class FeedbackSubjectHarness extends Model
{
    use ReceivesFeedback;
}

abstract class RelatedStateAuditHarness extends Component
{
    use AuditsRelatedStateChanges;
}

abstract class SignalsPanelHarness extends PanelProvider
{
    use TracksSignalsPanel;
}

abstract class ExperimentContextHarness extends Component
{
    use InteractsWithExperimentContext;
}

abstract class InventoryHarness extends Model
{
    use HasInventory;
    use HasSerialNumbers;
}

abstract class ModerationHarness extends Model
{
    use HasBlocks;
    use HasModerationActions;
}

abstract class AddressableHarness extends Model
{
    use HasAddresses;
}

abstract class ContactableHarness extends Model
{
    use HasContactMethods;
    use HasSocialProfiles;
}
