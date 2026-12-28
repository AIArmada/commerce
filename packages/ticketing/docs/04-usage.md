---
title: Usage Guide
---

# Usage Guide

## Making a Model Ticketable

Any Eloquent model can sell tickets by implementing `TicketableInterface`:

```php
use AIArmada\Ticketing\Contracts\TicketableInterface;
use AIArmada\Ticketing\Data\PricingMode;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Workshop extends Model implements TicketableInterface
{
    public function ticketTypes(): MorphMany
    {
        return $this->morphMany(TicketType::class, 'ticketable');
    }

    public function passes(): MorphMany
    {
        return $this->morphMany(Pass::class, 'ticketable');
    }

    public function effectivePricingMode(): PricingMode
    {
        return PricingMode::Paid;
    }

    public function transferWindowEndsAt(): ?CarbonImmutable
    {
        return $this->starts_at?->subHours(24);
    }
}
```

Configure the core registry when consumers need to resolve ticketables:

```php
use AIArmada\Ticketing\Support\TicketableTypeRegistry;

config()->set('ticketing.ticketable_types', [Workshop::class]);
app(TicketableTypeRegistry::class)->register(Workshop::class);
```

The `TicketableInterface` requires two methods. Eloquent relationships are defined on the host model separately:

| Method | Returns | Description |
|--------|---------|-------------|
| `effectivePricingMode()` | `PricingMode` | Default pricing mode for this model |
| `transferWindowEndsAt()` | `?CarbonImmutable` | Deadline for pass transfers, or null for no limit |

## Creating Ticket Types

Use `EnsureTicketTypeAction` to create or update a ticket type:

```php
use AIArmada\Ticketing\Features\TicketTypes\Actions\EnsureTicketTypeAction;

$ticketType = app(EnsureTicketTypeAction::class)->handle($workshop, [
    'name' => 'General Admission',
    'code' => 'GA',
    'price' => 50000, // 500.00 in minor units
    'currency' => 'MYR',
    'max_quantity' => 5,
    'sales_starts_at' => CarbonImmutable::now()->subDay(),
    'sales_ends_at' => $workshop->starts_at,
]);
```

Create ticketing records inside the current owner context. For an intentional
global operation, use an explicit `OwnerContext::withOwner(null, ...)` scope;
ownerless rows are not included in tenant reads.

### Ticket Type Parameters

| Parameter | Type | Description |
|-----------|------|-------------|
| `name` | `string` | Display name |
| `code` | `string` | Unique code for the ticket type |
| `price` | `int` | Price in minor units (e.g., cents/sen) |
| `currency` | `string` | ISO 4217 currency code |
| `max_quantity` | `?int` | Max tickets per purchase (null = unlimited) |
| `sales_starts_at` | `?CarbonImmutable` | When sales open (null = immediately) |
| `sales_ends_at` | `?CarbonImmutable` | When sales close (null = no end) |
| `access_type` | `?string` | `general`, `general_admission`, `reserved_seating`, `vip`, `complimentary`, `entry` |
| `seating_mode` | `?SeatingMode` | `null`, `general_admission`, `assigned`, `hybrid` |
| `admits_quantity` | `?int` | How many admissions one ticket grants (default `1`) |
| `min_quantity` | `?int` | Minimum purchasable quantity |
| `sort_order` | `?int` | Display order |
| `status` | `?string` | `draft`, `active`, `paused`, `sold_out`, `ended`, `cancelled` (default `active`) |
| `visibility` | `?string` | `public`, `private`, `hidden` (default `public`) |

`EnsureTicketTypeAction` whitelists the attributes above explicitly; anything else in the
array (for example `quota` or `pricing_mode`) is silently dropped. There is no `capacity`
column on `ticket_types` — per-scope capacity lives on `events` occurrences/sessions.

Ticket types support `public`, `private`, and `hidden` visibility. Hidden ticket types remain manageable in administrative queries but cannot be added to a cart and are excluded by `TicketType::public()`.

### Pricing Components

Link child ticket types as priced components of a parent type:

```php
$ticketType->components()->create([
    'component_ticket_type_id' => $feeTicketType->getKey(),
    'quantity' => 1,
]);
```

Use `ExpandTicketTypeComponentsAction` to expand `components → componentTicketType` by `quantity × multiplier`.

### Bundle Products

Link products that should be auto-added to cart when this ticket type is selected:

```php
$ticketType->bundleProducts()->create([
    'product_type' => $tShirt->getMorphClass(),
    'product_id' => $tShirt->getKey(),
    'quantity' => 1,
]);
```

> **Note**: Bundle products require `aiarmada/products` and `aiarmada/cart` to be installed. Required bundle lines stay synchronized with the parent ticket line whenever cart items are added, updated, or removed, including when a bundle line is manually removed or changed.

## Issuing Passes

Use `IssuePassesAction` to issue passes:

```php
use AIArmada\Ticketing\Features\Passes\Actions\IssuePassesAction;
use AIArmada\Ticketing\Data\PassIssuanceContext;

$context = new PassIssuanceContext(
    ticketTypeId: (string) $ticketType->getKey(),
    quantity: 2,
    holderAttributes: [
        ['name' => 'Alice', 'email' => 'alice@example.com'],
        ['name' => 'Bob', 'email' => 'bob@example.com'],
    ],
);

$passes = app(IssuePassesAction::class)->handle($context);
```

Each pass receives:
- A unique pass number (prefix from `ticketing.defaults.pass_no_prefix` plus 8 random uppercase characters, e.g. `PASS-3KD9FZQ1M`)
- A UUID `qr_code` and a 16-character random `barcode`
- Its initial state (`Issued`)

### Test factories

Ticket-type and pass factories require an explicit persisted ticketable host.
Use the `forHost()` state so the factory writes the host's morph class and key:

```php
use AIArmada\Events\Features\Catalog\Models\Event;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;

$event = Event::factory()->create();

$ticketType = TicketType::factory()->forHost($event)->create([
    'code' => 'GENERAL',
]);

$pass = Pass::factory()->forHost($event)->create([
    'ticket_type_id' => $ticketType->getKey(),
]);
```

Any registered Eloquent morph host is accepted. Calling either factory without
a host or explicit `ticketable_type` / `ticketable_id` throws instead of
inventing a placeholder morph target.

## Transferring a Pass

### Single Transfer

```php
use AIArmada\Ticketing\Features\Passes\Actions\TransferPassToHolderAction;
use AIArmada\Ticketing\Features\Passes\Models\PassHolder;

$newHolder = PassHolder::make([
    'name' => 'Charlie',
    'email' => 'charlie@example.com',
]);

app(TransferPassToHolderAction::class)->handle(
    pass: $pass,
    newHolder: $newHolder,
    reason: 'Gift',
);
```

### Authorizing a Transfer

Pass the acting user to enforce `PassTransferPolicy` (current-holder
ownership, validity, transfer window). Machine contexts (console, queue)
omit it:

```php
app(TransferPassToHolderAction::class)->handle(
    pass: $pass,
    newHolder: $newHolder,
    authorizedBy: auth()->user(),
);
```

### Checking Transfer Eligibility

`canTransfer()` lives on the transfer service, not on the model:

```php
use AIArmada\Ticketing\Contracts\PassTransferServiceInterface;

$transferService = app(PassTransferServiceInterface::class);

if ($transferService->canTransfer((string) $pass->getKey())) {
    // Pass is valid and not past its transfer_expires_at date
}
```

A pass can transfer when `Pass::isValid()` is `true` and it is not past
`transfer_expires_at`. `transfer_expires_at` is populated from the ticketable's
`transferWindowEndsAt()`. The deadline remains stored after expiry; null means no configured deadline.

## Bulk Transfer

Transfer multiple passes at once:

```php
use AIArmada\Ticketing\Features\Passes\Actions\BulkTransferPassesAction;

$result = app(BulkTransferPassesAction::class)->handle(
    passIds: [$pass1->getKey(), $pass2->getKey(), $pass3->getKey()],
    newHolder: $customer,
    reason: 'Bulk gift for corporate event',
);

$holders = $result; // Collection of newly current pass holders
```

The bulk transfer respects `config('ticketing.transfers.bulk_max_size')`, fails if any requested pass ID is outside the current owner scope, and rejects batches that mix owners. Each pass receives its own holder row: a `PassHolder` template is replicated per pass, and a persisted holder that already belongs to another pass is rejected. Holder attributes (`name`, `email`, `holder_type`/`holder_id`) are validated; linked holder rows must exist within the current owner scope.

### Holder switch and concurrency

A transfer owns the whole current-holder switch inside one transaction: the pass row is locked (`SELECT ... FOR UPDATE`) to serialize concurrent transfers of the same pass, the new holder is saved as non-current first, every other current holder row is unset, and only then is the new holder flipped to current. A `PassTransfer` row records the previous holder (resolved deterministically by `created_at`) for the audit trail, and new holder rows inherit the pass owner explicitly so they can never land in a different owner scope than their pass.

Exactly one current holder per pass is enforced by this locked sequence, not by a partial unique index; the pass-row lock already serializes the switch. Do not bypass `TransferPassToHolderAction` (or the `PassTransferServiceInterface::transfer()` boundary) with direct `is_current` writes — concurrent writers would reintroduce dual-current rows.

## Pass State Transitions

States and allowed transitions, exactly as configured in `States/PassState::config()`:

| Current State | Can transition to |
|---------------|-------------------|
| `Pending` | `Issued`, `Expired` |
| `Issued` | `Activated`, `Cancelled`, `Revoked`, `Expired` |
| `Activated` | `Used`, `Cancelled`, `Revoked`, `Expired` |
| `Cancelled` | `Revoked` |
| `Used` | `Revoked` |
| `Revoked` | `Voided` |
| `Voided` | *(terminal — no transitions)* |
| `Expired` | *(terminal — no transitions)* |

### Transition Actions

Each lifecycle transition runs through a feature-owned Action, which locks the current pass and persists the state machine transition:

```php
use AIArmada\Ticketing\Features\Passes\Actions\RevokePassAction;

// Activate at entry
app(\AIArmada\Ticketing\Features\Passes\Actions\ActivatePassAction::class)->handle($pass);

// Mark as used
app(\AIArmada\Ticketing\Features\Passes\Actions\UsePassAction::class)->handle($pass);

// Cancel
app(\AIArmada\Ticketing\Features\Passes\Actions\CancelPassAction::class)->handle($pass, 'Order refunded');

// Revoke for policy violation
app(RevokePassAction::class)->handle($pass, reason: 'Fraud detected');

// Void (admin action, only from Revoked)
app(\AIArmada\Ticketing\Features\Passes\Actions\VoidPassAction::class)->handle($pass, 'Duplicate issuance');

// Expire
app(\AIArmada\Ticketing\Features\Passes\Actions\ExpirePassAction::class)->handle($pass);
```

Lifecycle Actions persist the transition and timestamps atomically. Repeated requests for the same state are idempotent.

## Pass Delivery

The package dispatches `PassIssued` and `PassTransferred` events. When `aiarmada/orders` is installed, passes are automatically issued when an order transitions to `paid`. Issuance re-reads and locks the order before writing passes, so a cancel, full refund, or fraud transition that commits first wins and issues nothing.

Orders and passes may use different connections when Orders are moved to a
dedicated `ORDERS_DB_CONNECTION` and passes stay on the default connection.
Issuance locks the order on the Orders connection, writes passes and holders in
a transaction on the pass connection, and commits that child transaction while
the order row lock is still held. Pass events and notifications are deferred
until the order lock releases. A split issuance that starts inside an outer
transaction on either connection fails closed. Passes and pass holders must
share one connection.

### Order terminal pass revocation

When `aiarmada/orders` is installed and
`ticketing.features.auto_revoke_passes_on_order_terminal` is enabled (default),
these order events revoke passes created for that order:

- `OrderCanceled` revokes passes for a canceled order.
- `OrderFlaggedAsFraud` revokes passes for a fraudulent order.
- `OrderRefunded` revokes passes only after the live order reaches `Refunded`
  (a full refund); partial refunds leave passes untouched.

Revocation is owner-scoped and matches passes by `metadata.order_id`. It runs
through `RevokePassesForOrderAction` and `RevokePassAction`, so it is idempotent,
releases seat allocations, records `revoked_at`, and emits `PassRevoked` after
commit. Eligible states are `issued`, `activated`, `used`, and `cancelled`;
`pending`, `expired`, `voided`, and already `revoked` passes are skipped. Used
passes keep their `used_at` timestamp for audit history.

The listener re-reads and locks the order before revoking, so it serializes with
in-flight fulfillment. It does not introduce external I/O while the order lock
is held: pass, holder, and seat writes stay on their database connections, and
child after-commit callbacks are released after the order lock commits. Terminal
order events are after-commit notifications; replaying the same event is safe,
but applications that need guaranteed delivery after a process crash must replay
the terminal transition themselves.

The bound `PassDeliveryServiceInterface` is invoked with the issued pass IDs after the issuance transaction commits; order fulfillment chunks large quantities to the configured issuance limit and delivers each committed chunk. To send passes via email, implement `PassDeliveryServiceInterface`. Holder contact data
lives on the pass's current `PassHolder` row, not on the pass itself:

```php
use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;
use AIArmada\Ticketing\Features\Passes\Models\Pass;
use Illuminate\Support\Facades\Mail;

class EmailPassDeliveryService implements PassDeliveryServiceInterface
{
    public function deliver(string $passId): void
    {
        $this->deliverMany([$passId]);
    }

    public function deliverMany(array $passIds): void
    {
        $passes = Pass::query()->with('holder')->whereKey($passIds)->get();

        foreach ($passes as $pass) {
            $email = $pass->holder?->email;

            if ($email === null) {
                continue;
            }

            Mail::to($email)->send(new TicketMail($pass));
        }
    }
}
```

Bind your implementation:

```php
// AppServiceProvider
use AIArmada\Ticketing\Contracts\PassDeliveryServiceInterface;

public function boot(): void
{
    $this->app->bind(PassDeliveryServiceInterface::class, EmailPassDeliveryService::class);
}
```

## Owner Scoping

Passes use the `HasOwner` trait. Ticket types inherit owner boundaries from their ticketable model, and pass holders/transfers inherit from their pass:

```php
use AIArmada\CommerceSupport\Support\OwnerContext;

// Owner-scoped queries (default)
$passes = Pass::all(); // Only current owner's passes

// For specific owner
$passes = Pass::forOwner($owner)->get();

// Include global records
$passes = Pass::forOwner($owner, includeGlobal: true)->get();

// Global-only records
$passes = Pass::globalOnly()->get();

// Explicit owner context
OwnerContext::withOwner($owner, function () use ($pass) {
    app(TransferPassToHolderAction::class)->handle(
        pass: $pass,
        newHolder: $newHolder,
        reason: 'Corporate transfer',
    );
});

// Bypass owner scoping (use with caution)
$allPasses = Pass::withoutOwnerScope()->get();
```

## Events

| Event | Payload | Description |
|-------|---------|-------------|
| `PassIssued` | `$pass` (`PassData`), `$issuedAt` | Fired after issuance commits |
| `PassTransferred` | `$transfer` (`PassTransferData`) | Fired after transfer commits |

Listen to events as usual:

```php
use AIArmada\Ticketing\Events\PassTransferred;
use Illuminate\Support\Facades\Event;

Event::listen(function (PassTransferred $event): void {
    Log::info("Pass {$event->transfer->pass->pass_no} transferred");
});
```

## Canonical DTOs and component expansion

```php
use AIArmada\Ticketing\Features\TicketTypes\Actions\ExpandTicketTypeComponentsAction;
use AIArmada\Ticketing\Data\PassData;
use AIArmada\Ticketing\Data\TicketTypeData;

$typeDto = app(\AIArmada\Ticketing\Features\TicketTypes\Queries\MapTicketTypeData::class)->handle($ticketType);
$passDto = app(\AIArmada\Ticketing\Features\Passes\Queries\MapPassData::class)->handle($pass);
$components = app(ExpandTicketTypeComponentsAction::class)->handle($ticketType, multiplier: 2);
```

Use `MapTicketTypeData` and `MapPassData` at boundaries instead of hand-mapping models. `ExpandTicketTypeComponentsAction` expands `components → componentTicketType` by `quantity × multiplier` and returns an empty collection when there are no components.

## Ticketing owner guard

`TicketingOwnerGuard::assertRelations()` requires an owner or explicit global context, then checks each relation: `HasOwner` models must resolve in the current scope, and `eventOwnerRelation` models (via-event) must also resolve. Missing required relations throw `AuthorizationException`:

```php
use AIArmada\Ticketing\Support\TicketingOwnerGuard;

TicketingOwnerGuard::assertRelations($pass, [
    ['relation' => 'ticketType', 'required' => true],
]);
```

## Read next

- [Configuration](03-configuration.md) — Review configuration options
- [Troubleshooting](99-troubleshooting.md) — Debug common issues
