#!/usr/bin/env bash
set -euo pipefail

export AFFILIATE_NETWORK_POSTBACKS_ENABLED=true
export AFFILIATE_NETWORK_NOTIFICATIONS_ENABLED=false
export AFFILIATE_NETWORK_CREATOR_POSTBACKS_ENABLED=false
export AFFILIATE_NETWORK_OWNER_ENABLED=false
export APP_URL=http://127.0.0.1:8765

php artisan migrate --force --no-interaction

php <<'PHP'
<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (Composer\InstalledVersions::isInstalled('aiarmada/affiliates')) {
    throw new RuntimeException('Network runtime proof must not install Affiliates.');
}

$user = App\Models\User::query()->create([
    'name' => 'Standalone creator',
    'email' => 'creator@example.test',
    'password' => Illuminate\Support\Facades\Hash::make('fixture-only-password'),
]);
$site = AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite::forceCreate([
    'name' => 'Standalone merchant',
    'domain' => 'merchant.example.test',
    'status' => AIArmada\AffiliateNetwork\Data\SiteStatus::Verified,
    'verified_at' => Carbon\CarbonImmutable::now()->subDay(),
    'verification_method' => 'dns',
    'catalog_token_encrypted' => encrypt('fixture-only-site-token'),
    'budget_currency' => 'MYR',
    'prepaid_balance_minor' => 5000,
]);
$offer = AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer::forceCreate([
    'site_id' => $site->getKey(),
    'name' => 'Standalone offer',
    'slug' => 'standalone-offer',
    'status' => AIArmada\AffiliateNetwork\Data\OfferStatus::Published,
    'source' => AIArmada\AffiliateNetwork\Data\OfferSource::Manual,
    'visibility' => AIArmada\AffiliateNetwork\Data\OfferVisibility::Public,
    'payout_operator' => AIArmada\AffiliateNetwork\Data\PayoutOperator::HostManual,
    'rate_base_bp' => 1000,
    'network_fee_bp' => 2000,
    'currency' => 'MYR',
    'cookie_days' => 30,
    'locking_days' => 0,
    'requires_approval' => false,
    'landing_url' => 'https://merchant.example.test/offer',
    'published_at' => Carbon\CarbonImmutable::now()->subDay(),
]);
$link = $app->make(AIArmada\AffiliateNetwork\Features\Attribution\Actions\CreateOfferLink::class)
    ->execute((string) $offer->getKey(), (string) $user->getKey());

file_put_contents('affiliate-network-http-fixture.json', json_encode([
    'site' => $site->domain,
    'link_code' => $link->link->slug,
], JSON_THROW_ON_ERROR));
PHP

php -S 127.0.0.1:8765 -t public public/index.php > affiliate-network-http-server.log 2>&1 &
server_pid=$!
trap 'kill "$server_pid" 2>/dev/null || true; cat affiliate-network-http-server.log' EXIT

python3 - <<'PY'
import datetime
import json
import pathlib
import time
import urllib.error
import urllib.request

base = "http://127.0.0.1:8765"
fixture = json.loads(pathlib.Path("affiliate-network-http-fixture.json").read_text())
for attempt in range(50):
    try:
        with urllib.request.urlopen(base + "/up", timeout=2) as response:
            if response.status == 200:
                break
    except (OSError, urllib.error.URLError):
        time.sleep(0.2)
else:
    raise RuntimeError("Standalone Laravel server did not become healthy")

def send(path, payload, expected=200, token="fixture-only-site-token"):
    request = urllib.request.Request(
        base + "/api/affiliate-network/" + path,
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
        raise AssertionError(f"{path}: expected {expected}, got {status}: {body}")
    return body

now = datetime.datetime.now(datetime.timezone.utc).replace(microsecond=0)
root = {**fixture, "external_reference": "HTTP-ORDER-1", "event_type": "purchase"}
report = {
    **root,
    "revenue_minor": 10000,
    "currency": "MYR",
    "commission_minor": 1000,
    "commission_currency": "MYR",
    "commission_evidence_reference": "HTTP-EVIDENCE-1",
    "occurred_at": now.isoformat(),
    "network_clicked_at": (now - datetime.timedelta(minutes=1)).isoformat(),
    "engine_touch_at": None,
    "attribution_winner": "network",
    "attribution_decision_reason": "external_verified",
}
send("conversions", report, 401, "wrong-token")
result = send("conversions", report)
assert result["ok"] and not result["duplicate"], result
assert result["conversion"]["status"] == "posted", result
assert result["conversion"]["commissionMinor"] == 1000, result
assert result["conversion"]["payoutMinor"] == 800, result
assert result["conversion"]["fulfilledAt"] is None, result
assert send("conversions", report)["duplicate"] is True
send("conversions", {**report, "revenue_minor": 9999}, 409)
adjust = {
    **root,
    "adjustment_reference": "HTTP-REFUND-1",
    "delta_revenue_minor": -4000,
    "new_commission_minor": 600,
    "commission_evidence_reference": "HTTP-REFUND-EVIDENCE-1",
    "reason": "partial refund",
}
adjusted = send("conversions/adjust", adjust)
assert adjusted["conversion"]["commissionMinor"] == -400, adjusted
assert adjusted["conversion"]["payoutMinor"] == -320, adjusted
assert send("conversions/adjust", adjust)["conversion"]["id"] == adjusted["conversion"]["id"]
send("conversions/adjust", {**adjust, "new_commission_minor": 500}, 422)
reversed_result = send("conversions/void", {**root, "reason": "full refund"})
assert reversed_result["conversion"]["status"] == "reversed", reversed_result
assert send("conversions/void", {**root, "reason": "retry"})["duplicate"] is True
print("PASS: dependency-free merchant HTTP authentication, report, replay, correction and reversal")
PY

php <<'PHP'
<?php

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$legs = AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg::query();
$site = AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite::query()->sole();

if ((clone $legs)->count() !== 3
    || (clone $legs)->whereNotNull('fulfilled_at')->exists()
    || (clone $legs)->where('status', AIArmada\AffiliateNetwork\Data\LegStatus::Reversed)->count() !== 3
    || $site->prepaid_balance_minor !== 5000
    || Illuminate\Support\Facades\Schema::hasTable('affiliate_conversions')) {
    throw new RuntimeException('Standalone Network runtime produced inconsistent or non-independent ledger state.');
}

echo "PASS: standalone host-manual commercial ledger and funding are reconciled without Affiliates\n";
PHP
