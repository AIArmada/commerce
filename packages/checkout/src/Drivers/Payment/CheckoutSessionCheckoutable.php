<?php

declare(strict_types=1);

namespace AIArmada\Checkout\Drivers\Payment;

use AIArmada\Checkout\Data\PaymentRequest;
use AIArmada\Checkout\Models\CheckoutSession;
use AIArmada\Checkout\Support\CheckoutPaymentReference;
use AIArmada\CommerceSupport\Contracts\Payment\CheckoutableInterface;
use AIArmada\CommerceSupport\Contracts\Payment\LineItemInterface;
use Akaunting\Money\Currency;
use Akaunting\Money\Money;

/**
 * Adapts a CheckoutSession + frozen PaymentRequest into commerce-support's
 * universal CheckoutableInterface so any PaymentGatewayInterface can charge it.
 * The gateway receives one net settlement line, not an itemized tax invoice.
 * Its price and the exposed breakdown must reconcile to the frozen amount.
 */
final readonly class CheckoutSessionCheckoutable implements CheckoutableInterface
{
    public function __construct(
        private CheckoutSession $session,
        private PaymentRequest $request,
    ) {}

    /**
     * @return iterable<LineItemInterface>
     */
    public function getCheckoutLineItems(): iterable
    {
        return [new CheckoutSummaryLineItem($this->getCheckoutReference(), $this->request->description ?? 'Checkout ' . $this->getCheckoutReference(), $this->getCheckoutTotal())];
    }

    public function getCheckoutSubtotal(): Money
    {
        return $this->getCheckoutTotal();
    }

    public function getCheckoutDiscount(): Money
    {
        return $this->money(0);
    }

    public function getCheckoutTax(): Money
    {
        return $this->money(0);
    }

    public function getCheckoutTotal(): Money
    {
        return $this->money($this->request->amount);
    }

    public function getCheckoutCurrency(): string
    {
        return mb_strtoupper(mb_trim($this->request->currency));
    }

    public function getCheckoutReference(): string
    {
        return CheckoutPaymentReference::forSession($this->session);
    }

    public function getCheckoutNotes(): ?string
    {
        return $this->request->description;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCheckoutMetadata(): array
    {
        return $this->request->metadata;
    }

    private function money(int $minorAmount): Money
    {
        return new Money($minorAmount, new Currency($this->getCheckoutCurrency()));
    }
}
