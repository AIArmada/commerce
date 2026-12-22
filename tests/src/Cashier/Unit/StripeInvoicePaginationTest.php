<?php

declare(strict_types=1);

use AIArmada\Cashier\Contracts\BillableContract;
use AIArmada\Cashier\Drivers\Stripe\StripeInvoice as CashierStripeInvoice;
use AIArmada\Cashier\Drivers\StripeGateway;
use AIArmada\Commerce\Tests\Cashier\CashierTestCase;
use AIArmada\Commerce\Tests\Cashier\Fixtures\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Laravel\Cashier\Invoice;
use Stripe\Invoice as StripeInvoice;

uses(CashierTestCase::class);

it('loads more than 100 paid invoices using bounded Stripe cursor pages', function (): void {
    config()->set('commerce-support.owner.enabled', false);

    $user = new class extends User implements BillableContract
    {
        /** @var list<array<string, mixed>> */
        public array $requests = [];

        public function customerAddress(): array
        {
            return [];
        }

        public function preferredCurrency(): string
        {
            return 'USD';
        }

        public function preferredLocale(): ?string
        {
            return null;
        }

        public function invoices(bool $includePending = false, array $parameters = []): Collection
        {
            $this->requests[] = $parameters;
            $offset = isset($parameters['starting_after'])
                ? (int) mb_substr($parameters['starting_after'], 3)
                : 0;

            $invoices = [];

            for ($i = $offset + 1; $i <= min(250, $offset + $parameters['limit']); $i++) {
                $invoices[] = new Invoice($this, StripeInvoice::constructFrom([
                    'id' => 'in_' . $i,
                    'customer' => $this->stripe_id,
                    'status' => 'paid',
                ]));
            }

            return collect($invoices);
        }
    };

    $user->forceFill(['stripe_id' => 'cus_pagination']);

    $invoices = (new StripeGateway)->invoices($user, ['limit' => 201]);

    expect($invoices)->toHaveCount(201)
        ->and($invoices->first()->id())->toBe('in_1')
        ->and($invoices->last()->id())->toBe('in_201')
        ->and($user->requests)->toBe([
            ['limit' => 100, 'status' => 'paid'],
            ['limit' => 100, 'status' => 'paid', 'starting_after' => 'in_100'],
            ['limit' => 1, 'status' => 'paid', 'starting_after' => 'in_200'],
        ]);
});

it('returns CarbonImmutable instances for stripe invoice date and due date', function (): void {
    $created = 1700000000;
    $due = 1700604800;

    $withDueDate = new CashierStripeInvoice(StripeInvoice::constructFrom([
        'id' => 'in_immutable_due',
        'created' => $created,
        'due_date' => $due,
        'status' => 'open',
    ]));

    $withoutDueDate = new CashierStripeInvoice(StripeInvoice::constructFrom([
        'id' => 'in_immutable_null_due',
        'created' => $created,
        'due_date' => null,
        'status' => 'paid',
    ]));

    expect($withDueDate->date())->toBeInstanceOf(CarbonImmutable::class)
        ->and($withDueDate->date()->getTimestamp())->toBe($created)
        ->and($withDueDate->dueDate())->toBeInstanceOf(CarbonImmutable::class)
        ->and($withDueDate->dueDate()?->getTimestamp())->toBe($due)
        ->and($withoutDueDate->dueDate())->toBeNull();
});
