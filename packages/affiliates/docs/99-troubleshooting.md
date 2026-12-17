---
title: Troubleshooting
---

# Troubleshooting

Common issues and solutions when working with the affiliates package.

## Attribution Issues

### Affiliate Code Not Being Tracked

**Symptoms:** Visitors with affiliate links aren't being attributed.

**Check:**

1. **Middleware is registered:**
```php
// Check if middleware is in the web group
php artisan route:list --name=web
```

2. **Cookie tracking is enabled:**
```php
// config/affiliates.php
'cookies' => [
    'enabled' => true,
    'auto_register_middleware' => true,
],
```

3. **Query parameter is correct:**
```php
// Default: ?aff=CODE, ?affiliate=CODE, ?ref=CODE, ?referral=CODE
'cookies' => [
    'query_parameters' => ['aff', 'affiliate', 'ref', 'referral'],
],
```

4. **Affiliate exists and is active:**
```php
$affiliate = Affiliate::where('code', 'PARTNER42')->first();
$affiliate?->isActive(); // Should be true
```

### Attribution Not Persisting

**Check:**

1. **Cookie is being set:**
   - Open browser dev tools → Application → Cookies
   - Look for `affiliate_session` cookie

2. **Cookie settings are compatible:**
```php
'cookies' => [
    'same_site' => 'lax', // Try 'none' for cross-site
    'secure' => true,     // Must be true for 'none'
],
```

3. **Consent is not blocking:**
```php
'cookies' => [
    'require_consent' => false, // Or ensure consent cookie is set
],
```

### Self-Referral Being Blocked

**Symptoms:** Affiliate's own purchases aren't being credited.

**Check:**

```php
// config/affiliates.php
'tracking' => [
    'block_self_referral' => false, // Disable if affiliates can self-refer
],
```

## Commission Issues

### Commission Not Calculated

**Symptoms:** Conversions recorded with 0 commission.

**Check:**

1. **Affiliate has commission rate set:**
```php
$affiliate->commission_rate; // Should be > 0
$affiliate->commission_type; // CommissionType::Percentage or CommissionType::Fixed ('percentage' | 'fixed')
```

2. **Order total is provided:**
```php
// The payload key is `total` (minor units). `value_minor` is the persisted
// column name and is NOT read from the payload.
app(CartConversionRecording::class)->record($cart, [
    'external_reference' => 'ORD-123',
    'total' => 15000,     // Required for percentage commissions
    'subtotal' => 14000,
]);
```

### Wrong Commission Amount

**Check:**

1. **Rate is in correct units:**
   - Percentage: basis points (1000 = 10%)
   - Fixed: minor units (1500 = 15.00)

2. **Volume tiers are configured correctly:**
```php
AffiliateVolumeTier::where('program_id', $program->id)->get();
```

3. **Commission rules priority:**
```php
app(\AIArmada\Affiliates\Features\Commissions\Api\CommissionRulePreview::class)
    ->previewCatalogRules((string) $program->getKey(), [$context]);
```

4. **Opaque purpose:** affiliates with a host-defined non-commercial
`purpose` always record zero commission. This is intentional — only
`null`/`general` purposes earn. Fixed `reward_award` settlement is
unaffected.

## Identity Issues

### Sealed Identity on Claim

**Symptoms:** `IdentityProofApi::claim()` throws `SealedIdentityException`.

**Check:**

1. A claim row already exists for the affiliate (active or revoked — both
seal permanently). Replays by the same claimant return the active claim;
any other claimant, and any replay after revocation, is sealed.
2. Mutating writers must revalidate with `IdentityProofApi::assertActivityWritable()` under
the affiliate row lock immediately before writing; a claim committed
between validation and write seals the write.
3. PostgreSQL `REPEATABLE READ` transactions may fail with SQLSTATE `40001`
when locking an affiliate sealed after their snapshot was established.
Retry the whole transaction, including credential lookup and lock acquisition;
do not retry only the final write or continue in the failed transaction.

### Capability Rejected Without Sealing

**Symptoms:** `InvalidArgumentException` mentioning expired, consumed,
revoked, or invalid capability.

**Check:** the capability row state (`status`, `expires_at`,
`consumed_at`, `revoked_at`), not the seal — the seal only fires when a
claim row exists. A second `IdentityProofApi::issueOwnershipCapability()` while one is
active throws; wait for expiry/revocation instead of reissuing.

## Payout Issues

### Conversions Not Appearing in Payouts

**Check:**

1. **Conversion status is Approved:**
```php
$conversion->status; // Should be an ApprovedConversion state
```

If you are using the maturity workflow, a conversion may sit in `Qualified` until `php artisan affiliates:process-maturity` promotes it.

2. **Maturity period has passed:**
```php
// config/affiliates.php
'payouts' => [
    'maturity_days' => 30,
],

// Check maturity
$conversion->occurred_at->addDays(30)->isPast();
```

3. **No active holds:**
```php
app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutHoldReader::class)->hasActive((string) $affiliate->getKey()); // Should be false
```

4. **Minimum payout threshold:**
```php
// config/affiliates.php
'payouts' => [
    'minimum_amount' => 5000, // $50.00
],

// Affiliate must have at least this amount available for the selected legal payer and currency
app(\AIArmada\Affiliates\Features\Conversions\Api\BalanceReader::class)->find((string) $affiliate->getKey(), 'USD', $payerReference)?->availableMinor >= 5000;
```

### Payout Processing Fails

**Check:**

1. **Payout method is configured:**
```php
app(\AIArmada\Affiliates\Features\Payouts\Api\PayoutMethodReader::class)->hasVerified((string) $affiliate->getKey());
```

2. **Provider credentials are set:**
```php
// config/affiliates.php
'payouts' => [
    'paypal' => [
        'client_id' => env('AFFILIATES_PAYPAL_CLIENT_ID'), // Set?
    ],
],
```

### Payout Completion Blocked

The completion gate refuses the payout (`PAYOUT_COMPLETION_BLOCKED`
on the operation, reason on the payout timeline):

1. **Affiliate can no longer receive payouts** (paused, or disabled
   without an override): cancel the payout and re-create it with a
   `payout_override_reason` when the balance was legitimately earned —
   via `PayoutAdministration::create()` attributes or the payout create form's override
   field. The reason is audited onto `metadata.payout_override` and
   stamped with `override_completed_at` on completion. Note the gate
   also covers manual-record payouts (resolved via the payee), but
   completing one debits no balance because no funds were reserved:
   exclude unreserved payouts when investigating reconciliation
   discrepancies.
2. **A linked conversion left `Approved` out of band:** the whole
   completion aborts rather than paying a partial batch. Inspect the
   drifted conversion, restore it to `Approved` if the move was a
   mistake, then retry.
3. **Payout links conversions across N affiliates:** a payout must
   belong to one affiliate. Unlink the foreign conversions (or split
   into per-affiliate payouts) and retry.
4. **Payout names no affiliate:** manual-record payouts resolve
   eligibility through the payee — set an affiliate `payee_type` /
   `payee_id` before completing.
5. **Affiliate missing or outside the payout owner scope:** the
   affiliate was deleted or lives under another owner. Restore it, or
   move the payout into the owning scope, and retry.

> [!WARNING]
> Never cancel a payout the provider already paid: cancel returns the
> funds and releases the conversions, so a paid-then-cancelled payout
> double-pays when re-created. If money moved, complete (with an
> override when the affiliate was disabled mid-flight) instead of
> cancelling.

## Multi-Tenancy Issues

### Affiliates Showing Across Tenants

**Check:**

1. **Owner mode is enabled:**
```php
// config/affiliates.php
'owner' => [
    'enabled' => true,
],
```

2. **Owner resolver is bound:**
```php
app(OwnerResolverInterface::class)->resolve(); // Should return ?RecordReference
```

3. **Queries are using owner scope:**
```php
// Good
Affiliate::query()->get(); // Auto-scoped when enabled

// Bad (bypasses scope)
Affiliate::withoutOwnerScope()->get();
```

### New Records Not Getting Owner

**Check:**

1. **Auto-assign is enabled:**
```php
'owner' => [
    'auto_assign_on_create' => true,
],
```

2. **Owner context is available:**
```php
OwnerContext::resolve(); // Should return Model, not null
```

3. **Not explicitly setting null:**
```php
// This bypasses auto-assign
Affiliate::create([
    'owner_type' => null,
    'owner_id' => null,
]);
```

## Performance Issues

### Slow Attribution Queries

**Solutions:**

1. **Add indexes (already included in migrations):**
```php
$table->index(['owner_type', 'owner_id']);
$table->index(['status', 'activated_at']);
$table->index(['affiliate_id', 'status']);
```

2. **Use query caching:**
```php
$affiliate = Cache::remember(
    "affiliate:code:{$code}",
    3600,
    fn () => Affiliate::where('code', $code)->first()
);
```

### High Memory Usage in Commands

**Solutions:**

1. **Use chunking:**
```php
Affiliate::chunk(100, function ($affiliates) {
    foreach ($affiliates as $affiliate) {
        // Process
    }
});
```

2. **Disable query log in production:**
```php
DB::disableQueryLog();
```

## Fraud Detection Issues

### Too Many False Positives

**Solutions:**

1. **Tune velocity thresholds:**
```php
'fraud' => [
    'velocity' => [
        'max_clicks_per_hour' => 200,     // Increase
        'max_conversions_per_day' => 100, // Increase
    ],
],
```

2. **Adjust blocking threshold:**
```php
'fraud' => [
    'blocking_threshold' => 200, // Higher = less strict
],
```

3. **Disable specific checks:**
```php
'fraud' => [
    'velocity' => ['enabled' => false],
    'anomaly' => ['geo' => ['enabled' => false]],
],
```

## Debugging Tips

### Enable Query Logging

```php
DB::enableQueryLog();

// Run your code

dd(DB::getQueryLog());
```

### Check Event Dispatch

```php
Event::fake([AffiliateAttributed::class]);

// Run attribution

Event::assertDispatched(AffiliateAttributed::class);
```

### Test Services in Tinker

```bash
php artisan tinker
```

```php
$affiliateLookup = app(\AIArmada\Affiliates\Features\Identity\Api\AffiliateDirectory::class);
$affiliate = $affiliateLookup->findByCode('PARTNER42');
$affiliate;
```

### Inspect Middleware

```php
// Check if middleware is applied
Route::getRoutes()->getByName('home')->middleware();
```

## Getting Help

If you're still experiencing issues:

1. Check the [GitHub Issues](https://github.com/aiarmada/commerce/issues)
2. Review the test suite for expected behavior
3. Enable debug logging temporarily
4. Reach out on community channels
