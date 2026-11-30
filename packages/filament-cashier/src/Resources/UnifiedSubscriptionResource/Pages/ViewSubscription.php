<?php

declare(strict_types=1);

namespace AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource\Pages;

use AIArmada\Cashier\Actions\ChangeCustomerSubscription;
use AIArmada\Cashier\Policies\SubscriptionPolicy;
use AIArmada\Cashier\Queries\FindOwnerSubscription;
use AIArmada\Cashier\Support\UnifiedSubscription;
use AIArmada\FilamentCashier\Resources\UnifiedSubscriptionResource;
use Filament\Actions;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;

final class ViewSubscription extends Page
{
    protected static string $resource = UnifiedSubscriptionResource::class;

    #[Locked]
    public string $gateway = '';

    #[Locked]
    public string $subscriptionId = '';

    protected ?UnifiedSubscription $subscription = null;

    public function mount(string $record): void
    {
        $parts = explode('-', $record, 2);

        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            abort(404);
        }

        [$this->gateway, $this->subscriptionId] = $parts;

        $this->resolveAndAuthorize();
    }

    public function hydrate(): void
    {
        $this->resolveAndAuthorize();
    }

    private function resolveAndAuthorize(): void
    {
        $subscription = app(FindOwnerSubscription::class)->handle($this->gateway, $this->subscriptionId);

        if ($subscription === null) {
            abort(404);
        }

        $user = auth()->user();

        if (! $user instanceof Model || ! app(SubscriptionPolicy::class)->view($user, $subscription->original)) {
            throw new AuthorizationException('Not authorized to view this subscription.');
        }

        $this->subscription = $subscription;
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('infolist'),
        ]);
    }

    public function getDefaultTestingSchemaName(): string
    {
        return 'infolist';
    }

    public function infolist(Schema $schema): Schema
    {
        if ($this->subscription === null) {
            return $schema;
        }

        $sub = $this->subscription;

        return $schema
            ->state([
                'id' => $sub->id,
                'gateway' => $sub->gateway,
                'gateway_label' => $sub->gatewayConfig()['label'],
                'type' => $sub->type,
                'plan_id' => $sub->planId,
                'amount' => $sub->formattedAmount(),
                'currency' => $sub->currency,
                'quantity' => $sub->quantity,
                'status' => $sub->status->label(),
                'status_color' => $sub->status->color(),
                'status_icon' => $sub->status->icon(),
                'billing_cycle' => $sub->billingCycle(),
                'trial_ends_at' => $sub->trialEndsAt?->format('M d, Y'),
                'ends_at' => $sub->endsAt?->format('M d, Y'),
                'next_billing' => $sub->nextBillingDate?->format('M d, Y'),
                'created_at' => $sub->createdAt->format('M d, Y H:i'),
                'external_id' => $sub->getExternalId(),
            ])
            ->components([
                Section::make(__('filament-cashier::subscriptions.details.overview'))
                    ->schema([
                        Grid::make(3)
                            ->schema([
                                TextEntry::make('amount')
                                    ->label('Amount')
                                    ->size('lg')
                                    ->weight('bold'),

                                TextEntry::make('quantity')
                                    ->label('Quantity'),

                                TextEntry::make('billing_cycle')
                                    ->label('Billing Cycle'),
                            ]),

                        Grid::make(4)
                            ->schema([
                                TextEntry::make('status')
                                    ->label('Status')
                                    ->badge()
                                    ->color(fn () => $sub->status->color()),

                                TextEntry::make('gateway_label')
                                    ->label('Gateway')
                                    ->badge()
                                    ->color(fn () => $sub->gatewayConfig()['color']),

                                TextEntry::make('type')
                                    ->label('Type'),

                                TextEntry::make('plan_id')
                                    ->label('Plan'),
                            ]),
                    ]),

                Section::make(__('filament-cashier::subscriptions.details.billing_info'))
                    ->schema([
                        Grid::make(4)
                            ->schema([
                                TextEntry::make('created_at')
                                    ->label('Created'),

                                TextEntry::make('trial_ends_at')
                                    ->label('Trial Ends')
                                    ->placeholder('—'),

                                TextEntry::make('next_billing')
                                    ->label('Next Billing')
                                    ->placeholder('—'),

                                TextEntry::make('ends_at')
                                    ->label('Ends At')
                                    ->placeholder('—'),
                            ]),
                    ]),

                Section::make(__('filament-cashier::subscriptions.details.gateway_details', [
                    'gateway' => $sub->gatewayConfig()['label'],
                ]))
                    ->schema($this->getGatewayDetailsSchema()),
            ]);
    }

    public function getHeading(): string
    {
        if ($this->subscription === null) {
            return __('filament-cashier::subscriptions.details.title');
        }

        return $this->subscription->gatewayConfig()['label'] . ': ' . $this->subscription->type . ' Subscription';
    }

    public function getSubheading(): ?string
    {
        return $this->subscription?->planId;
    }

    public function getBreadcrumbs(): array
    {
        $crumbs = [
            UnifiedSubscriptionResource::getUrl('index') => __('filament-cashier::subscriptions.plural'),
        ];

        if ($this->subscription !== null) {
            $crumbs[] = $this->getHeading();
        }

        return $crumbs;
    }

    protected function getHeaderActions(): array
    {
        if ($this->subscription === null) {
            return [];
        }

        return [
            Actions\Action::make('cancel')
                ->label(__('filament-cashier::subscriptions.actions.cancel'))
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible($this->subscription->status->isCancelable())
                ->requiresConfirmation()
                ->modalHeading(__('filament-cashier::subscriptions.actions.cancel_heading', [
                    'gateway' => $this->subscription?->gatewayConfig()['label'] ?? '',
                ]))
                ->modalDescription(__('filament-cashier::subscriptions.actions.cancel_description'))
                ->action(function (): void {
                    $user = auth()->user();

                    if ($this->subscription === null || ! $user instanceof Model) {
                        throw new AuthorizationException('Not authorized to cancel this subscription.');
                    }

                    $subscription = app(FindOwnerSubscription::class)->handle(
                        $this->gateway,
                        $this->subscriptionId,
                    );

                    if ($subscription === null || ! app(SubscriptionPolicy::class)->cancel($user, $subscription->original)) {
                        throw new AuthorizationException('Not authorized to cancel this subscription.');
                    }

                    app(ChangeCustomerSubscription::class)->cancelForOwner($user, $subscription->gateway, $subscription->id);
                    $this->resolveAndAuthorize();
                }),

            Actions\Action::make('resume')
                ->label(__('filament-cashier::subscriptions.actions.resume'))
                ->icon('heroicon-o-play')
                ->color('success')
                ->visible($this->subscription?->status->isResumable() ?? false)
                ->action(function (): void {
                    $user = auth()->user();

                    if ($this->subscription === null || ! $user instanceof Model) {
                        throw new AuthorizationException('Not authorized to resume this subscription.');
                    }

                    $subscription = app(FindOwnerSubscription::class)->handle(
                        $this->gateway,
                        $this->subscriptionId,
                    );

                    if ($subscription === null || ! app(SubscriptionPolicy::class)->resume($user, $subscription->original)) {
                        throw new AuthorizationException('Not authorized to resume this subscription.');
                    }

                    app(ChangeCustomerSubscription::class)->resumeForOwner($user, $subscription->gateway, $subscription->id);
                    $this->resolveAndAuthorize();
                }),

            Actions\Action::make('view_external')
                ->label(__('filament-cashier::subscriptions.actions.view_external', [
                    'gateway' => $this->subscription->gatewayConfig()['label'],
                ]))
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->visible($this->subscription !== null)
                ->url($this->subscription?->externalDashboardUrl())
                ->openUrlInNewTab(),
        ];
    }

    /**
     * @return array<Component>
     */
    protected function getGatewayDetailsSchema(): array
    {
        if ($this->subscription === null) {
            return [];
        }

        $sub = $this->subscription;

        if ($sub->gateway === 'stripe') {
            return [
                Grid::make(2)
                    ->schema([
                        TextEntry::make('external_id')
                            ->label(__('filament-cashier::subscriptions.details.subscription_id'))
                            ->copyable(),

                        TextEntry::make('stripe_customer_id')
                            ->label(__('filament-cashier::subscriptions.details.customer_id'))
                            ->state(fn () => $sub->original->stripe_id ?? $sub->original->user->stripe_id ?? '—')
                            ->copyable(),
                    ]),
            ];
        }

        if ($sub->gateway === 'chip') {
            return [
                Grid::make(2)
                    ->schema([
                        TextEntry::make('external_id')
                            ->label(__('filament-cashier::subscriptions.details.subscription_id'))
                            ->copyable(),

                        TextEntry::make('chip_customer_id')
                            ->label(__('filament-cashier::subscriptions.details.customer_id'))
                            ->state(function () use ($sub): string {
                                $billable = $sub->original->getRelationValue('billable');

                                if (is_object($billable) && method_exists($billable, 'chipId')) {
                                    return $billable->chipId() ?? '—';
                                }

                                return $sub->original->chip_client_id ?? '—';
                            })
                            ->copyable(),
                    ]),
            ];
        }

        return [
            TextEntry::make('external_id')
                ->label(__('filament-cashier::subscriptions.details.subscription_id'))
                ->copyable(),
        ];
    }
}
