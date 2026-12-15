#!/usr/bin/env bash
set -euo pipefail

test "$AFFILIATE_CONSUMER_MODE" = both
test "$DB_DATABASE" = affiliate_consumer
php <<'PHP'
<?php
$pdo = new PDO('pgsql:host=' . getenv('DB_HOST') . ';port=' . getenv('DB_PORT') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));
$pdo->exec('CREATE DATABASE affiliate_managed_consumer');
PHP

export DB_DATABASE=affiliate_managed_consumer
export AFFILIATE_NETWORK_POSTBACKS_ENABLED=true
export AFFILIATE_NETWORK_NOTIFICATIONS_ENABLED=false
export AFFILIATE_NETWORK_CREATOR_POSTBACKS_ENABLED=false
export AFFILIATE_NETWORK_OWNER_ENABLED=false
export AFFILIATES_OWNER_ENABLED=false
export AFFILIATES_NOTIFICATIONS_ENABLED=false
export AFFILIATES_SINGLE_PAYER_REFERENCE=fixture-only-payer
export APP_URL=http://127.0.0.1:8766

cat > app/Providers/AppServiceProvider.php <<'PHP'
<?php

namespace App\Providers;

use AIArmada\Affiliates\Features\Attribution\Api\MerchantEventEvidenceVerifier;
use AIArmada\Affiliates\Features\Attribution\Api\VerifiedMerchantEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(MerchantEventEvidenceVerifier::class, static fn () => new class implements MerchantEventEvidenceVerifier
        {
            public function verify(string $scopeReference, string $externalReference, string $eventType): ?VerifiedMerchantEvent
            {
                $fixture = json_decode(file_get_contents(base_path('managed-merchant-source.json')), true, flags: JSON_THROW_ON_ERROR);

                if ($scopeReference !== $fixture['site_id'] || $eventType !== 'purchase'
                    || ! in_array($externalReference, ['HTTP-MANAGED-1', 'HTTP-MANAGED-ALIAS'], true)) {
                    return null;
                }

                return new VerifiedMerchantEvent(
                    provider: 'fixture-merchant-source',
                    providerEventId: 'one-managed-economic-event',
                    scopeReference: $fixture['site_id'],
                    externalReference: $externalReference,
                    eventType: 'purchase',
                    revenueMinor: 10000,
                    currency: 'MYR',
                    occurredAt: CarbonImmutable::parse($fixture['occurred_at']),
                    engineTouchAt: null,
                    networkClickId: $fixture['network_click_id'],
                );
            }
        });
    }
}
PHP

php artisan migrate --force --no-interaction

php <<'PHP'
<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$affiliate = AIArmada\Affiliates\Features\Identity\Models\Affiliate::create([
    'name' => 'Managed creator',
    'code' => 'HTTPMANAGED',
    'handle' => 'http-managed',
    'status' => 'active',
    'commission_type' => 'percentage',
    'commission_rate' => 1000,
    'currency' => 'MYR',
]);
$program = AIArmada\Affiliates\Features\Programs\Models\AffiliateProgram::create([
    'name' => 'Managed HTTP program',
    'status' => AIArmada\Affiliates\Enums\ProgramStatus::Active,
    'commission_type' => AIArmada\Affiliates\Enums\CommissionType::Percentage,
    'default_commission_rate_basis_points' => 1000,
    'currency' => 'MYR',
    'requires_approval' => false,
]);
AIArmada\Affiliates\Features\Programs\Models\AffiliateProgramMembership::create([
    'program_id' => $program->getKey(),
    'affiliate_id' => $affiliate->getKey(),
    'status' => AIArmada\Affiliates\Enums\MembershipStatus::Approved,
    'applied_at' => now()->subMinutes(2),
    'approved_at' => now()->subMinute(),
]);

$site = AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite::forceCreate([
    'name' => 'Managed independent merchant',
    'domain' => 'managed-merchant.example.test',
    'status' => AIArmada\AffiliateNetwork\Data\SiteStatus::Verified,
    'verified_at' => Carbon\CarbonImmutable::now()->subDay(),
    'verification_method' => 'dns',
    'catalog_token_encrypted' => encrypt('fixture-only-managed-token'),
    'budget_currency' => 'MYR',
    'prepaid_balance_minor' => 5000,
    'require_settled_for_payout' => false,
]);
$offer = AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer::forceCreate([
    'site_id' => $site->getKey(),
    'managed_program_id' => $program->getKey(),
    'name' => 'Managed HTTP offer',
    'slug' => 'managed-http-offer',
    'status' => AIArmada\AffiliateNetwork\Data\OfferStatus::Published,
    'source' => AIArmada\AffiliateNetwork\Data\OfferSource::Manual,
    'visibility' => AIArmada\AffiliateNetwork\Data\OfferVisibility::Public,
    'payout_operator' => AIArmada\AffiliateNetwork\Data\PayoutOperator::AffiliateLedger,
    'rate_base_bp' => 9500,
    'network_fee_bp' => 2000,
    'currency' => 'MYR',
    'cookie_days' => 30,
    'locking_days' => 0,
    'requires_approval' => false,
    'landing_url' => 'https://managed-merchant.example.test/offer',
    'published_at' => Carbon\CarbonImmutable::now()->subDay(),
]);
$link = $app->make(AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink::class)
    ->execute((string) $offer->getKey(), (string) $affiliate->getKey());
$at = Carbon\CarbonImmutable::now()->startOfSecond();
$click = AIArmada\Links\Models\LinkClick::create([
    'link_id' => $link->link_id,
    'subject_type' => $link->link->subject_type,
    'subject_id' => $link->canonical_tracking_link_id,
    'occurred_at' => $at,
    'is_bot' => false,
]);

file_put_contents('managed-merchant-source.json', json_encode([
    'site_id' => $site->getKey(),
    'network_click_id' => $click->getKey(),
    'occurred_at' => $at->toIso8601String(),
], JSON_THROW_ON_ERROR));
file_put_contents('managed-merchant-client.json', json_encode([
    'site' => $site->domain,
    'link_code' => $link->link->slug,
    'network_click_id' => $click->getKey(),
    'occurred_at' => $at->toIso8601String(),
    'network_clicked_at' => $at->toIso8601String(),
], JSON_THROW_ON_ERROR));
PHP

php -S 127.0.0.1:8766 -t public public/index.php > managed-merchant-http-server.log 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true; cat managed-merchant-http-server.log' EXIT

python3 - <<'PY'
import json
import pathlib
import time
import urllib.error
import urllib.request

base = "http://127.0.0.1:8766"
fixture = json.loads(pathlib.Path("managed-merchant-client.json").read_text())
for _ in range(50):
    try:
        with urllib.request.urlopen(base + "/up", timeout=2) as response:
            if response.status == 200:
                break
    except (OSError, urllib.error.URLError):
        time.sleep(0.2)
else:
    raise RuntimeError("Managed Laravel server did not become healthy")

def send(payload, expected=200, token="fixture-only-managed-token"):
    request = urllib.request.Request(
        base + "/api/affiliate-network/conversions",
        data=json.dumps(payload).encode(),
        headers={"Content-Type": "application/json", "Accept": "application/json", "Authorization": "Bearer " + token},
        method="POST",
    )
    try:
        with urllib.request.urlopen(request, timeout=10) as response:
            status = response.status
            body = json.load(response)
    except urllib.error.HTTPError as error:
        status = error.code
        body = json.load(error)
    if status != expected:
        raise AssertionError(f"Managed report: expected {expected}, got {status}: {body}")
    return body

report = {
    **fixture,
    "external_reference": "HTTP-MANAGED-1",
    "event_type": "purchase",
    "revenue_minor": 10000,
    "currency": "MYR",
    "engine_touch_at": None,
}
send(report, 401, "wrong-token")
send({**report, "external_reference": "UNVERIFIED-MERCHANT-EVENT"}, 422)
send({**report, "revenue_minor": 9999}, 422)
send({**report, "commission_minor": 9900, "commission_currency": "MYR", "commission_evidence_reference": "caller-assertion"}, 422)
result = send(report)
assert result["ok"] and not result["duplicate"], result
assert result["conversion"]["status"] == "posted", result
assert result["conversion"]["commissionMinor"] == 1000, result
assert result["conversion"]["payoutMinor"] == 800, result
assert result["conversion"]["fulfilledAt"] is not None, result
assert send(report)["duplicate"] is True
send({**report, "external_reference": "HTTP-MANAGED-ALIAS"}, 409)
print("PASS: dependency-free merchant reports independently verified managed events without executing commissions locally")
PY

php <<'PHP'
<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$leg = AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg::query()->sole();
$posting = AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion::query()->sole();
$link = AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink::query()->sole();

if ($posting->accepted_external_leg_id !== $leg->id
    || $posting->affiliate_id !== $leg->affiliate_id
    || $posting->affiliate_link_id !== $leg->canonical_tracking_link_id
    || $posting->commission_minor !== $leg->payout_minor
    || $posting->payer_reference !== 'fixture-only-payer'
    || $posting->status->equals(AIArmada\Affiliates\Features\Conversions\States\PaidConversion::class)
    || $link->conversions !== 1
    || AIArmada\Affiliates\Features\Attribution\Models\MerchantEventIdentity::query()->count() !== 1) {
    throw new RuntimeException('Managed HTTP proof produced inconsistent native obligations or duplicate identity claims.');
}

echo "PASS: one canonical commercial leg and native payer-scoped obligation, no claim of cash payment\n";
PHP
