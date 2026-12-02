<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\FilamentCashierChip\Fixtures\User;
use AIArmada\Commerce\Tests\FilamentCashierChip\TestCase;
use AIArmada\FilamentCashierChip\Concerns\InteractsWithBillable;
use AIArmada\FilamentCashierChip\CustomerPortal\Pages\PaymentMethods;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

uses(TestCase::class);

it('returns the loaded current team billable when the authenticated user exposes currentTeam', function (): void {
    $team = new User;
    $team->forceFill([
        'name' => 'Team Account',
        'email' => 'team@example.test',
    ]);

    $user = new class extends User
    {
        public function currentTeam(): BelongsTo
        {
            return $this->belongsTo(User::class, 'id');
        }
    };

    $user->forceFill([
        'name' => 'Member',
        'email' => 'member@example.test',
    ]);
    $user->setRelation('currentTeam', $team);

    Auth::guard()->setUser($user);

    $probe = new class
    {
        use InteractsWithBillable;

        public function resolveBillable(): ?Model
        {
            return $this->getBillable();
        }
    };

    expect($probe->resolveBillable())->toBe($team);
});

it('gracefully handles billables without payment method mutator methods', function (): void {
    $billable = new class extends Model
    {
        protected $guarded = [];
    };

    $page = new class($billable) extends PaymentMethods
    {
        public function __construct(private readonly Model $testBillable) {}

        protected function getBillable(): ?Model
        {
            return $this->testBillable;
        }
    };

    $page->setAsDefault('pm_missing');
    $page->deletePaymentMethod('pm_missing');

    $notifications = sent_filament_notifications();
    $titles = collect($notifications)->pluck('title')->all();

    expect($titles)
        ->toContain(__('Unable to update payment method'))
        ->toContain(__('Unable to delete payment method'));
});

it('reuses one explicit setup key while resolving the portal URL', function (): void {
    $billable = new class extends Model
    {
        /** @var list<array<string, mixed>> */
        public array $setupCalls = [];

        /**
         * @param  array<string, mixed>  $options
         */
        public function setupPaymentMethodUrl(array $options = []): string
        {
            $this->setupCalls[] = $options;

            return 'https://gate.chip-in.asia/checkout/setup-1';
        }
    };

    $page = new class($billable) extends PaymentMethods
    {
        public function __construct(private readonly Model $testBillable) {}

        protected function getBillable(): ?Model
        {
            return $this->testBillable;
        }

        /**
         * @param  array<string, mixed>  $parameters
         */
        protected function billingRoute(string $name, array $parameters = []): string
        {
            return 'https://example.test/billing/payment-methods';
        }
    };

    expect($page->getAddPaymentMethodUrl())
        ->toBe('https://gate.chip-in.asia/checkout/setup-1')
        ->and($page->getAddPaymentMethodUrl())
        ->toBe('https://gate.chip-in.asia/checkout/setup-1')
        ->and($billable->setupCalls)
        ->toHaveCount(1);

    $key = $billable->setupCalls[0]['idempotency_key'] ?? null;

    expect($key)
        ->toBeString()
        ->not->toBeEmpty()
        ->and($page->setupPaymentMethodIdempotencyKey)
        ->toBe($key);
});

it('locks the cached payment setup redirect and refuses unsafe urls', function (): void {
    expect((new ReflectionProperty(PaymentMethods::class, 'addPaymentMethodUrl'))->getAttributes(Locked::class))->toHaveCount(1);

    $page = new PaymentMethods;
    $page->addPaymentMethodUrl = 'https://user:secret@gate.chip-in.asia/checkout/setup';

    expect($page->getAddPaymentMethodUrl())->toBe('#')
        ->and($page->redirectToAddPaymentMethod())->toBeNull();
});
