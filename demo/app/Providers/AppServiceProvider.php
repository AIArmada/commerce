<?php

declare(strict_types=1);

namespace App\Providers;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Authz\Features\Authorization\Models\Permission;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Cart\Features\LiveCart\Models\CartModel;
use AIArmada\Cashier\Cashier;
use AIArmada\CashierChip\Billing\Cashier as CashierChip;
use AIArmada\CashierChip\Features\Subscriptions\Models\Subscription;
use AIArmada\Checkout\Runtime\PaymentGatewayResolverInterface;
use AIArmada\Chip\Events\PurchasePaid;
use AIArmada\Chip\Features\Collect\Models\ChipCustomerLink;
use AIArmada\Chip\Features\Collect\Models\Client;
use AIArmada\Chip\Features\Collect\Models\Payment;
use AIArmada\Chip\Features\Collect\Models\Purchase;
use AIArmada\CommerceSupport\Contracts\OwnerResolverInterface;
use AIArmada\CommerceSupport\Data\RecordReference;
use AIArmada\CommerceSupport\Support\EloquentRecordReference;
use AIArmada\Customers\Models\Customer;
use AIArmada\Docs\Features\Approvals\Models\DocApproval;
use AIArmada\Docs\Features\Delivery\Models\DocEmailTemplate;
use AIArmada\Docs\Features\Lifecycle\Models\DocStatusHistory;
use AIArmada\Docs\Features\Numbering\Models\DocSequence;
use AIArmada\Docs\Features\Templates\Models\DocTemplate;
use AIArmada\Docs\Models\Doc;
use AIArmada\Growth\Models\Assignment;
use AIArmada\Growth\Models\Experiment;
use AIArmada\Growth\Models\Variant as GrowthVariant;
use AIArmada\Inventory\Features\Backorders\Models\InventoryBackorder;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryDemandHistory;
use AIArmada\Inventory\Features\Replenishment\Models\InventoryReorderSuggestion;
use AIArmada\Inventory\Features\Replenishment\Models\InventorySupplierLeadtime;
use AIArmada\Inventory\Features\Reservations\Models\InventoryAllocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryLevel;
use AIArmada\Inventory\Features\Stock\Models\InventoryLocation;
use AIArmada\Inventory\Features\Stock\Models\InventoryMovement;
use AIArmada\Inventory\Features\Traceability\Models\InventoryBatch;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerial;
use AIArmada\Inventory\Features\Traceability\Models\InventorySerialHistory;
use AIArmada\Inventory\Features\Valuation\Models\InventoryCostLayer;
use AIArmada\Inventory\Features\Valuation\Models\InventoryStandardCost;
use AIArmada\Inventory\Features\Valuation\Models\InventoryValuationSnapshot;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Orders\Models\JntOrderItem;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Models\OrderItem;
use AIArmada\Pricing\Models\Price;
use AIArmada\Pricing\Models\PriceList;
use AIArmada\Pricing\Models\PriceTier;
use AIArmada\Products\Models\Attribute;
use AIArmada\Products\Models\AttributeGroup;
use AIArmada\Products\Models\AttributeSet;
use AIArmada\Products\Models\AttributeValue;
use AIArmada\Products\Models\Category;
use AIArmada\Products\Models\Collection;
use AIArmada\Products\Models\Option;
use AIArmada\Products\Models\OptionValue;
use AIArmada\Products\Models\Product;
use AIArmada\Products\Models\Variant;
use AIArmada\Promotions\Models\Promotion;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\SignalIdentity;
use AIArmada\Signals\Features\Ingestion\Models\SignalSession;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use AIArmada\Tax\Models\TaxClass;
use AIArmada\Tax\Models\TaxExemption;
use AIArmada\Tax\Models\TaxRate;
use AIArmada\Tax\Models\TaxZone;
use AIArmada\Vouchers\Features\Lifecycle\Models\Voucher;
use AIArmada\Vouchers\Features\Lifecycle\Models\VoucherUsage;
use App\Checkout\DemoPaymentProcessor;
use App\Checkout\DemoRequestExperimentSubjectResolver;
use App\Listeners\HandleChipPaymentSuccess;
use App\Models\User;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        config()->set('commerce-support.owner.team_type', User::class);
        config()->set('cashier.default', 'chip');
        config()->set('cashier.models.billable', User::class);
        config()->set('checkout.owner.enabled', true);
        config()->set('checkout.payment.default_gateway', $this->defaultCheckoutGateway());
        config()->set('checkout.payment.gateway_priority', ['chip', 'demo', 'cashier-chip', 'cashier']);
        foreach (['success', 'failure', 'cancel'] as $callback) {
            config()->set("checkout.routes.callbacks.{$callback}.demo", "payment/demo/{$callback}");
        }
        config()->set('checkout.redirects.success', '/order/{order_id}/success');
        config()->set('checkout.redirects.failure', '/checkout?checkout_result=failed&checkout_session_id={session_id}');
        config()->set('checkout.redirects.cancel', '/checkout?checkout_result=cancelled&checkout_session_id={session_id}');
        config()->set('customers.features.owner.enabled', true);
        config()->set('growth.features.owner.enabled', true);
        config()->set('growth.features.experiment_middleware.enabled', true);
        config()->set('growth.http.experiment_middleware.subject_resolver', DemoRequestExperimentSubjectResolver::class);
        config()->set('inventory.owner.enabled', true);
        config()->set('orders.owner.enabled', true);
        config()->set('products.features.owner.enabled', true);
        config()->set('signals.owner.enabled', true);
        config()->set('signals.integrations.browser.enabled', true);
        config()->set('signals.integrations.cart.enabled', true);
        config()->set('signals.integrations.filament_cart.enabled', true);
        config()->set('filament-growth.features.dashboard', false);
        config()->set('filament-signals.features.dashboard', false);
        config()->set('filament-cart.owner.enabled', true);
        config()->set('pricing.features.owner.enabled', true);
        config()->set('tax.features.owner.enabled', true);
        config()->set('tax.features.exemptions.entities.' . User::class, ['label' => 'User', 'global' => true]);
        config()->set('vouchers.owner.enabled', true);
        config()->set('jnt.owner.enabled', true);
        config()->set('affiliates.owner.enabled', true);
        config()->set('docs.owner.enabled', true);

        // Demo-only: avoid requiring puppeteer (Browsershot) during simulated webhooks.
        config()->set('chip.integrations.docs.paid_doc_type', null);

        Cashier::useCustomerModel(User::class);
        CashierChip::useCustomerModel(User::class);

        $this->app->afterResolving(PaymentGatewayResolverInterface::class, function (PaymentGatewayResolverInterface $resolver): void {
            if (! $resolver->hasGateway('demo')) {
                $resolver->register('demo', $this->app->make(DemoPaymentProcessor::class));
            }
        });

        $this->app->bind(OwnerResolverInterface::class, function (): OwnerResolverInterface {
            return new class implements OwnerResolverInterface
            {
                /**
                 * Default to the seeded admin owner, while still allowing demo owner switching
                 * through the session-backed /demo/owner/{user} route.
                 */
                public function resolve(): ?RecordReference
                {
                    $request = request();

                    if ($request->hasSession()) {
                        $ownerId = $request->session()->get('demo_owner_id');

                        if (is_string($ownerId) || is_int($ownerId)) {
                            $sessionOwner = User::query()->find((string) $ownerId);

                            if ($sessionOwner instanceof Model) {
                                return EloquentRecordReference::fromModel($sessionOwner);
                            }
                        }
                    }

                    $owner = User::query()
                        ->where('email', 'admin@commerce.demo')
                        ->first();

                    if ($owner instanceof Model) {
                        return EloquentRecordReference::fromModel($owner);
                    }

                    return EloquentRecordReference::fromModel(User::query()->first());
                }
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::unguard();

        Relation::enforceMorphMap([
            'order' => Order::class,
            'order_item' => OrderItem::class,
            'chip_client' => Client::class,
            'chip_customer_link' => ChipCustomerLink::class,
            'chip_purchase' => Purchase::class,
            'chip_payment' => Payment::class,
            'subscription' => Subscription::class,
            'price' => Price::class,
            'price_list' => PriceList::class,
            'price_tier' => PriceTier::class,
            'promotion' => Promotion::class,
            'affiliate' => Affiliate::class,
            'affiliate_attribution' => AffiliateAttribution::class,
            'affiliate_conversion' => AffiliateConversion::class,
            'affiliate_fraud_signal' => AffiliateFraudSignal::class,
            'doc' => Doc::class,
            'doc_approval' => DocApproval::class,
            'doc_email_template' => DocEmailTemplate::class,
            'doc_sequence' => DocSequence::class,
            'doc_status_history' => DocStatusHistory::class,
            'doc_template' => DocTemplate::class,
            'product' => Product::class,
            'product_variant' => Variant::class,
            'product_option' => Option::class,
            'product_option_value' => OptionValue::class,
            'product_collection' => Collection::class,
            'product_attribute' => Attribute::class,
            'product_attribute_group' => AttributeGroup::class,
            'product_attribute_set' => AttributeSet::class,
            'product_attribute_value' => AttributeValue::class,
            'category' => Category::class,
            'user' => User::class,
            'customer' => Customer::class,
            'customer_group' => \AIArmada\Customers\Features\Segmentation\Models\CustomerGroup::class,
            'cart' => CartModel::class,
            'tax_zone' => TaxZone::class,
            'tax_rate' => TaxRate::class,
            'tax_class' => TaxClass::class,
            'tax_exemption' => TaxExemption::class,
            'inventory_allocation' => InventoryAllocation::class,
            'inventory_backorder' => InventoryBackorder::class,
            'inventory_batch' => InventoryBatch::class,
            'inventory_cost_layer' => InventoryCostLayer::class,
            'inventory_demand_history' => InventoryDemandHistory::class,
            'inventory_level' => InventoryLevel::class,
            'inventory_location' => InventoryLocation::class,
            'inventory_movement' => InventoryMovement::class,
            'inventory_reorder_suggestion' => InventoryReorderSuggestion::class,
            'inventory_serial' => InventorySerial::class,
            'inventory_serial_history' => InventorySerialHistory::class,
            'inventory_standard_cost' => InventoryStandardCost::class,
            'inventory_supplier_leadtime' => InventorySupplierLeadtime::class,
            'inventory_valuation_snapshot' => InventoryValuationSnapshot::class,
            'permission' => Permission::class,
            'role' => Role::class,
            'growth_assignment' => Assignment::class,
            'growth_experiment' => Experiment::class,
            'growth_variant' => GrowthVariant::class,
            'signal_event' => SignalEvent::class,
            'signal_identity' => SignalIdentity::class,
            'signal_session' => SignalSession::class,
            'tracked_property' => TrackedProperty::class,
            'jnt_order' => JntOrder::class,
            'jnt_order_item' => JntOrderItem::class,
            'jnt_tracking_event' => JntTrackingEvent::class,
            'voucher' => Voucher::class,
            'voucher_usage' => VoucherUsage::class,
        ]);

        // Register CHIP webhook listeners for order processing
        Event::listen(PurchasePaid::class, HandleChipPaymentSuccess::class);

        FilamentTimezone::set('Asia/Kuala_Lumpur');
    }

    private function defaultCheckoutGateway(): string
    {
        $chipApiKey = config('chip.collect.api_key');
        $chipBrandId = config('chip.collect.brand_id');

        return is_string($chipApiKey) && $chipApiKey !== '' && is_string($chipBrandId) && $chipBrandId !== ''
            ? 'chip'
            : 'demo';
    }
}
