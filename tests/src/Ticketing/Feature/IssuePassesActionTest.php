<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Ticketing\Contracts\PassIssuerInterface;
use AIArmada\Ticketing\Data\PassIssuanceContext;
use AIArmada\Ticketing\Events\PassIssued;
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesAction;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\Passes\Persistence\PassIssuer;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;

function createTicketTypeForTest(): TicketType
{
    return TicketType::factory()->forHost(ticketingHost())->create([
        'ticketable_type' => TicketType::class,
        'ticketable_id' => TicketType::factory()->forHost(ticketingHost())->create()->getKey(),
    ]);
}

it('rolls back all passes when issuance fails partway through the issuer loop', function (): void {
    $ticketType = createTicketTypeForTest();
    $countBefore = Pass::count();

    $failingIssuer = new class($ticketType) implements PassIssuerInterface
    {
        public int $callCount = 0;

        public function __construct(private readonly TicketType $ticketType) {}

        public function issuePassesFor(PassIssuanceContext $context): array
        {
            $this->callCount++;

            for ($i = 0; $i < $context->quantity; $i++) {
                $pass = new Pass;
                $pass->ticketable_type = $this->ticketType->ticketable_type;
                $pass->ticketable_id = $this->ticketType->ticketable_id;
                $pass->ticket_type_id = $context->ticketTypeId;
                $pass->pass_no = 'PASS-FAIL-' . $this->callCount . '-' . $i;
                $pass->status = 'issued';
                $pass->issued_at = $context->issuedAt;
                $pass->save();

                if ($i >= 2) {
                    throw new RuntimeException('Simulated failure after pass ' . $i);
                }
            }

            return [];
        }
    };

    app()->instance(PassIssuerInterface::class, $failingIssuer);

    $context = new PassIssuanceContext(
        ticketTypeId: (string) $ticketType->getKey(),
        quantity: 5,
    );

    try {
        app(IssuePassesAction::class)->handle($context);
    } catch (RuntimeException) {
        // Expected
    }

    expect(Pass::count())->toBe($countBefore);
});

it('commits all passes on successful issuance', function (): void {
    $ticketType = createTicketTypeForTest();
    $countBefore = Pass::count();

    $passes = new Collection;
    for ($i = 0; $i < 3; $i++) {
        $pass = new Pass;
        $pass->ticketable_type = $ticketType->ticketable_type;
        $pass->ticketable_id = $ticketType->ticketable_id;
        $pass->ticket_type_id = $ticketType->getKey();
        $pass->pass_no = 'PASS-SUCCESS-' . $i;
        $pass->status = 'issued';
        $pass->issued_at = now();
        $pass->save();
        $passes->push($pass);
    }

    $issuer = new class($passes) implements PassIssuerInterface
    {
        public function __construct(private Collection $passes) {}

        public function issuePassesFor(PassIssuanceContext $context): array
        {
            return $this->passes->modelKeys();
        }
    };

    app()->instance(PassIssuerInterface::class, $issuer);

    $result = app(IssuePassesAction::class)->handle(new PassIssuanceContext(
        ticketTypeId: (string) $ticketType->getKey(),
        quantity: 3,
    ));

    expect($result)->toHaveCount(3);
    expect(Pass::count())->toBe($countBefore + 3);
});

it('inserts a pass batch and dispatches one event per pass after commit', function (): void {
    $ticketType = createTicketTypeForTest();

    Event::fake([PassIssued::class]);

    $passes = app(PassIssuer::class)->issuePassesFor(new PassIssuanceContext(
        ticketTypeId: (string) $ticketType->getKey(),
        quantity: 3,
    ));

    expect($passes)->toHaveCount(3)
        ->and(Pass::query()->whereKey($passes)->pluck('pass_no')->unique())->toHaveCount(3)
        ->and(Pass::query()->whereIn('id', $passes)->count())->toBe(3);

    Event::assertDispatched(PassIssued::class, 3);
});

it('generates pass numbers that are unique across owners', function (): void {
    $ownerA = User::query()->create([
        'name' => 'Pass Number Owner A',
        'email' => 'pass-number-owner-a@example.com',
        'password' => 'secret',
    ]);

    $ownerB = User::query()->create([
        'name' => 'Pass Number Owner B',
        'email' => 'pass-number-owner-b@example.com',
        'password' => 'secret',
    ]);

    OwnerContext::withOwner($ownerA, fn (): Pass => Pass::factory()->forHost(ticketingHost())->create([
        'pass_no' => 'PASS-DUPLICAT',
    ]));

    $ticketType = OwnerContext::withOwner($ownerB, fn (): TicketType => createTicketTypeForTest());

    Str::createRandomStringsUsingSequence([
        'DUPLICAT',
        'UNIQUE01',
        'BARCODEVALUE1234',
    ]);

    try {
        $passes = OwnerContext::withOwner($ownerB, fn (): array => app(PassIssuer::class)->issuePassesFor(
            new PassIssuanceContext(
                ticketTypeId: (string) $ticketType->getKey(),
                quantity: 1,
            )
        ));
    } finally {
        Str::createRandomStringsNormally();
    }

    expect(OwnerContext::withOwner($ownerB, fn () => Pass::query()->findOrFail($passes[0])->pass_no))->toBe('PASS-UNIQUE01');
});
