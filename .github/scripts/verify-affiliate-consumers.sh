#!/usr/bin/env bash
set -euo pipefail
evidence_dir="${RUNNER_TEMP:?}/affiliate-consumer-proof"
mkdir -p "$evidence_dir"
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT
composer create-project laravel/laravel "$scratch/template" '^13.0' --no-install --no-scripts --no-interaction --prefer-dist --no-progress
failures=0
set +e
for mode in affiliates network both; do
  (
    set -euo pipefail
    echo "=== Affiliate consumer mode: $mode ==="
    cp -a "$scratch/template" "$scratch/$mode"
    cd "$scratch/$mode"
    export AFFILIATE_CONSUMER_MODE="$mode"
    python3 - <<'PY'
import json
import os
import pathlib

root = pathlib.Path(os.environ["GITHUB_WORKSPACE"])
mode = os.environ["AFFILIATE_CONSUMER_MODE"]
selected = {
    "affiliates": ["aiarmada/affiliates"],
    "network": ["aiarmada/affiliate-network"],
    "both": ["aiarmada/affiliates", "aiarmada/affiliate-network"],
}[mode]
locked = json.loads((root / "composer.lock").read_text())
versions = {p["name"]: p["version"] for p in locked["packages"] + locked["packages-dev"]}
path = pathlib.Path("composer.json")
manifest = json.loads(path.read_text())
manifest["require"] = {"php": "^8.6", "laravel/framework": versions["laravel/framework"]}
manifest["require"].update({name: "dev-consumer" for name in selected})
manifest["require-dev"] = {}
manifest["scripts"] = {}
manifest["minimum-stability"] = "dev"
manifest["prefer-stable"] = True
manifest["repositories"] = []
pending = list(selected)
seen = set()
while pending:
    name = pending.pop()
    if name in seen:
        continue
    seen.add(name)
    package = root / "packages" / name.removeprefix("aiarmada/")
    metadata = json.loads((package / "composer.json").read_text())
    manifest["repositories"].append({
        "type": "path",
        "url": str(package),
        "options": {"symlink": False, "versions": {name: "dev-consumer"}},
    })
    pending.extend(dep for dep in metadata.get("require", {}) if dep.startswith("aiarmada/"))
path.write_text(json.dumps(manifest, indent=4) + "\n")
PY
    composer update --no-scripts --no-interaction --prefer-dist --no-progress
    cp .env.example .env
    export APP_ENV=local APP_DEBUG=true DB_CONNECTION=pgsql CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
    php artisan key:generate --force
    php artisan package:discover --ansi
    cat > affiliate-proof.php <<'PHP'
<?php

require 'vendor/autoload.php';

$mode = getenv('AFFILIATE_CONSUMER_MODE');
$enabled = in_array('--enabled', $argv, true);
$affiliates = $mode !== 'network';
$network = $mode !== 'affiliates';

if (Composer\InstalledVersions::isInstalled('aiarmada/affiliates') !== $affiliates
    || Composer\InstalledVersions::isInstalled('aiarmada/affiliate-network') !== $network) {
    throw new RuntimeException('Affiliate package installation is not isolated.');
}

$app = require 'bootstrap/app.php';
try {
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
} catch (AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled $exception) {
    if ($mode === 'network' && $enabled) {
        echo 'PASS: explicit activation without Affiliates fails closed'.PHP_EOL;
        exit(0);
    }

    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage().PHP_EOL);
    exit(1);
}

if ($mode === 'network' && $enabled) {
    fwrite(STDERR, 'FAIL: explicit integration booted without Affiliates'.PHP_EOL);
    exit(1);
}

if ($affiliates) {
    if (! $app->bound(AIArmada\Affiliates\Contracts\MerchantLedger::class)
        || ! $app->bound(AIArmada\Affiliates\Features\Programs\Api\ProgramEnrollment::class)
        || ! $app->bound(AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration::class)) {
        throw new RuntimeException('Native Affiliates bindings are missing.');
    }

    $pipeline = $app->make(AIArmada\Affiliates\Features\Conversions\Api\OrderCommissionPipeline::class);
    $expected = $enabled
        ? AIArmada\AffiliateNetwork\Drivers\Affiliates\NetworkOrderCommissionPipeline::class
        : AIArmada\Affiliates\Features\Conversions\EntryPoints\Listeners\RecordCommissionForOrder::class;
    if (! $pipeline instanceof $expected) {
        throw new RuntimeException('Unexpected native commission pipeline.');
    }
}

if ($network) {
    $identity = $app->make(AIArmada\AffiliateNetwork\Contracts\AffiliateIdentityResolver::class);
    $authority = $app->make(AIArmada\AffiliateNetwork\Contracts\ProgramAttributionAuthority::class);
    $fulfillment = $app->make(AIArmada\AffiliateNetwork\Contracts\Fulfillment::class);
    if ($app->bound(AIArmada\AffiliateNetwork\Contracts\NetworkLedger::class) !== $enabled
        || $app->bound(AIArmada\AffiliateNetwork\Contracts\ManagedProgramCommission::class) !== $enabled
        || $fulfillment->fulfillsAutomatically(AIArmada\AffiliateNetwork\Data\PayoutOperator::HostManual)) {
        throw new RuntimeException('Unexpected optional integration or manual fulfillment state.');
    }

    if ($enabled) {
        if (! $identity instanceof AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliatesIdentityDriver
            || ! $authority instanceof AIArmada\AffiliateNetwork\Drivers\Affiliates\AffiliateProgramAttributionAuthority
            || ! $fulfillment->fulfillsAutomatically(AIArmada\AffiliateNetwork\Data\PayoutOperator::AffiliateLedger)) {
            throw new RuntimeException('Explicit native integration did not activate.');
        }
    } else {
        if (! $identity instanceof AIArmada\AffiliateNetwork\Drivers\UserKeyIdentityDriver
            || ! $authority instanceof AIArmada\AffiliateNetwork\Drivers\ExternalProgramAttributionAuthority) {
            throw new RuntimeException('Standalone Network changed authority without explicit activation.');
        }

        $touch = Carbon\CarbonImmutable::now();
        if ($authority->decide(null, $touch, 'network', 'external_verified', false)['attribution_winner'] !== 'network') {
            throw new RuntimeException('Standalone external attribution is unavailable.');
        }

        try {
            $fulfillment->fulfillsAutomatically(AIArmada\AffiliateNetwork\Data\PayoutOperator::AffiliateLedger);
            throw new RuntimeException('Missing ledger silently accepted automatic fulfillment.');
        } catch (AIArmada\AffiliateNetwork\Exceptions\AffiliatesNotInstalled) {
        }
    }
}

echo 'PASS: '.$mode.' integration '.($enabled ? 'enabled' : 'disabled').PHP_EOL;
PHP
    php affiliate-proof.php

    if [[ "$mode" == network ]]; then
      bash "$GITHUB_WORKSPACE/.github/scripts/verify-affiliate-network-runtime.sh"
    fi

    if [[ "$mode" == network || "$mode" == both ]]; then
      mkdir -p config
      printf '%s\n' '<?php return ["integrations" => ["affiliates" => ["enabled" => true]]];' > config/affiliate-network.php
      php affiliate-proof.php --enabled
      if [[ "$mode" == both ]]; then
        bash "$GITHUB_WORKSPACE/.github/scripts/verify-affiliate-managed-runtime.sh"
      fi
    fi
  ) 2>&1 | tee "$evidence_dir/consumer-$mode.txt"
  status=$?
  if [[ "$status" != 0 ]]; then
    failures=$((failures + 1))
    echo "FAIL: $mode ($status)"
  fi
done
set -e
test "$failures" -eq 0
