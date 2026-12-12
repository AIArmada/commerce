#!/usr/bin/env bash
set -euo pipefail
evidence_dir="${RUNNER_TEMP:?}/dune-consumer-proof"
mkdir -p "$evidence_dir"
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT
composer create-project laravel/laravel "$scratch/template" '^13.0' --no-install --no-scripts --no-interaction --prefer-dist --no-progress
failures=0
set +e
for mode in runtime boost dune both; do
  (
    set -euo pipefail
    echo "=== Consumer mode: $mode ==="
    cp -a "$scratch/template" "$scratch/$mode"
    cd "$scratch/$mode"
    export CONSUMER_MODE="$mode"
    python3 - <<'PY'
import json
import os
import pathlib
import xml.etree.ElementTree as ET

root = pathlib.Path(os.environ["GITHUB_WORKSPACE"])
mode = os.environ["CONSUMER_MODE"]
locked = json.loads((root / "composer.lock").read_text())
versions = {p["name"]: p["version"] for p in locked["packages"] + locked["packages-dev"]}
path = pathlib.Path("composer.json")
manifest = json.loads(path.read_text())
manifest["require"] = {
    "php": "^8.6",
    "laravel/framework": versions["laravel/framework"],
    "aiarmada/commerce-support": "dev-consumer",
    "aiarmada/chip": "dev-consumer",
    "aiarmada/jnt": "dev-consumer",
}
manifest["require-dev"] = {}
manifest["scripts"] = {}
manifest["minimum-stability"] = "stable"
manifest["prefer-stable"] = True
manifest["repositories"] = [
    {
        "type": "path",
        "url": str(root / "packages/commerce-support"),
        "options": {"symlink": False, "versions": {"aiarmada/commerce-support": "dev-consumer"}},
    },
    {
        "type": "path",
        "url": str(root / "packages/chip"),
        "options": {"symlink": False, "versions": {"aiarmada/chip": "dev-consumer"}},
    },
]
manifest["repositories"].append({
    "type": "path",
    "url": str(root / "packages/jnt"),
    "options": {"symlink": False, "versions": {"aiarmada/jnt": "dev-consumer"}},
})
if mode == "runtime":
    for name in ("seating", "ticketing"):
        package = f"aiarmada/{name}"
        manifest["require"][package] = "dev-consumer"
        manifest["repositories"].append({
            "type": "path",
            "url": str(root / "packages" / name),
            "options": {"symlink": False, "versions": {package: "dev-consumer"}},
        })
if mode == "both":
    manifest["require"]["aiarmada/shipping"] = "dev-consumer"
    manifest["repositories"].append({
        "type": "path",
        "url": str(root / "packages/shipping"),
        "options": {"symlink": False, "versions": {"aiarmada/shipping": "dev-consumer"}},
    })
manifest.setdefault("config", {}).setdefault("allow-plugins", {}).update({
    "pestphp/pest-plugin": True,
    "phpstan/extension-installer": True,
})
if mode in ("dune", "both"):
    manifest["repositories"].append({
        "type": "path",
        "url": str(root / "vendor/aiarmada/dune"),
        "options": {"symlink": False, "versions": {"aiarmada/dune": versions["aiarmada/dune"]}},
    })
    manifest["require-dev"]["aiarmada/dune"] = versions["aiarmada/dune"]
if mode in ("boost", "both"):
    manifest["require-dev"]["laravel/boost"] = versions["laravel/boost"]
    pathlib.Path("boost.json").write_text(json.dumps({
        "agents": ["codex"],
        "guidelines": True,
        "mcp": False,
        "packages": ["aiarmada/commerce-support"] + (["aiarmada/dune"] if mode == "both" else []),
        "skills": ["commerce-support-development"] + (["dune-development"] if mode == "both" else []),
    }, indent=4) + "\n")
path.write_text(json.dumps(manifest, indent=4) + "\n")
config = ET.parse("phpunit.xml")
php = config.getroot().find("php")
if php is not None:
    for env in list(php.findall("env")):
        if env.get("name") in ("DB_CONNECTION", "DB_DATABASE", "DB_URL"):
            php.remove(env)
    ET.SubElement(php, "env", name="DB_CONNECTION", value="pgsql")
    ET.SubElement(php, "env", name="DB_DATABASE", value="dune_test")
config.write("phpunit.xml", encoding="utf-8", xml_declaration=True)
PY
    composer update --no-scripts --no-interaction --prefer-dist --no-progress
    cp .env.example .env
    export APP_ENV=local APP_DEBUG=true DB_CONNECTION=pgsql CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync
    php artisan key:generate --force
    find vendor/aiarmada/commerce-support/src vendor/aiarmada/chip/src -name feature.json -type f -delete
    php artisan package:discover --ansi
    php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$checks = [
    AIArmada\CommerceSupport\Features\ReferenceData\Api\ReferenceDataApi::class => AIArmada\CommerceSupport\Features\ReferenceData\Queries\EloquentReferenceDataApi::class,
    AIArmada\CommerceSupport\Features\Webhooks\Api\WebhookRetention::class => AIArmada\CommerceSupport\Features\Webhooks\Actions\RetainWebhookCalls::class,
    AIArmada\Chip\Features\Collect\Api\PurchaseOperations::class => AIArmada\Chip\Features\Collect\Actions\PurchasesApi::class,
];
foreach ($checks as $contract => $implementation) {
    if (! $app->bound($contract) || $app->getAlias($contract) !== $contract || ($app->getBindings()[$contract]['concrete'] ?? null) === null) {
        throw new RuntimeException("Missing native binding: ".$contract);
    }
    if ($contract !== AIArmada\Chip\Features\Collect\Api\PurchaseOperations::class && ! $app->make($contract) instanceof $implementation) {
        throw new RuntimeException("Wrong native implementation: ".$contract);
    }
}
foreach ([AIArmada\CommerceSupport\Features\ReferenceData\FeatureServiceProvider::class, AIArmada\Chip\Features\Collect\FeatureServiceProvider::class] as $provider) {
    if (! $app->getProvider($provider) instanceof $provider) {
        throw new RuntimeException("Missing native provider: ".$provider);
    }
}
PHP
    php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$shippingExpected = getenv('CONSUMER_MODE') === 'both';
if (Composer\InstalledVersions::isInstalled('aiarmada/shipping') !== $shippingExpected) {
    throw new RuntimeException('Unexpected Shipping installation state.');
}
$mapper = $app->make(AIArmada\Jnt\Contracts\StatusMappingStrategyInterface::class);
$registry = $app->make(AIArmada\Jnt\Support\StatusMappingStrategyRegistry::class);
$tracking = $app->make(AIArmada\Jnt\Features\Tracking\Actions\JntTrackingService::class);
$code = AIArmada\Jnt\Enums\ScanTypeCode::PARCEL_SIGNED->value;
if (! $tracking instanceof AIArmada\Jnt\Features\Tracking\Actions\JntTrackingService
    || $mapper->resolve($code) !== AIArmada\Jnt\Data\TrackingStatus::Delivered
    || ! $registry->has('jnt')) {
    throw new RuntimeException('Native J&T tracking is unavailable.');
}
$shippingMapper = AIArmada\Jnt\Drivers\JntShippingStatusMapper::class;
if ($app->bound($shippingMapper) !== $shippingExpected) {
    throw new RuntimeException('Unexpected optional Shipping mapper binding.');
}
if ($shippingExpected) {
    $mapper = $app->make($shippingMapper);
    if ($mapper->map($code) !== AIArmada\Shipping\Data\TrackingStatus::SignedFor
        || ! $app->make(AIArmada\Shipping\ShippingManager::class)->driver('jnt') instanceof AIArmada\Jnt\Drivers\JntShippingDriver) {
        throw new RuntimeException('Optional J&T Shipping integration is unavailable.');
    }
}
echo "PASS: native J&T tracking; Shipping ".($shippingExpected ? 'present' : 'absent').PHP_EOL;
PHP
    if [[ "$mode" == runtime ]]; then
      php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

if (! Composer\InstalledVersions::isInstalled('aiarmada/ticketing')
    || Composer\InstalledVersions::isInstalled('aiarmada/inventory')) {
    throw new RuntimeException('Ticketing standalone proof requires Ticketing without Inventory.');
}

$ticket = new AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;
if ($ticket->getTotalOnHand() !== 0 || $ticket->getTotalAvailable() !== 0 || $ticket->hasInventory(1)) {
    throw new RuntimeException('Standalone ticket stock queries must report no inventory.');
}
foreach (['inventoryLevels', 'inventoryMovements', 'inventoryAllocations'] as $method) {
    try {
        $ticket->{$method}();
        throw new RuntimeException('An inventory relation was fabricated without Inventory.');
    } catch (LogicException $exception) {
        if ($exception->getMessage() !== 'Ticket inventory relations require aiarmada/inventory.') {
            throw $exception;
        }
    }
}
echo "PASS: Ticketing without Inventory; native optional relation boundary".PHP_EOL;
PHP
    fi
    php artisan list --raw > artisan-commands.txt
    grep -q '^commerce:install ' artisan-commands.txt
    php <<'PHP'
<?php
require "vendor/autoload.php"; $mode = getenv("CONSUMER_MODE"); if (!class_exists(AIArmada\CommerceSupport\SupportServiceProvider::class) || Composer\InstalledVersions::isInstalled("aiarmada/dune") !== in_array($mode, ["dune", "both"], true) || Composer\InstalledVersions::isInstalled("laravel/boost") !== in_array($mode, ["boost", "both"], true)) { exit(1); }
PHP
    test -z "$(find vendor/aiarmada/commerce-support/resources/boost -iname 'laravel-dune*' -o -iname 'dune-development')"
    if [[ "$mode" == dune || "$mode" == both ]]; then
      vendor/bin/dune install --dry-run
      vendor/bin/dune install
      vendor/bin/dune doctor
      test -f .agents/skills/dune-development/SKILL.md
    fi
    if [[ "$mode" == boost || "$mode" == both ]]; then
      php artisan boost:install --guidelines --skills --no-interaction
      php artisan boost:update --no-interaction
      if [[ "$mode" == both ]]; then
        vendor/bin/dune sync
        vendor/bin/dune doctor
      fi
      grep -q 'Commerce Support' AGENTS.md
    fi
    if [[ "$mode" == both ]]; then
      rm -rf vendor
      rm -f bootstrap/cache/packages.php bootstrap/cache/services.php bootstrap/cache/config.php
      composer install --no-dev --optimize-autoloader --classmap-authoritative --no-scripts --no-interaction --prefer-dist --no-progress
      find vendor/aiarmada/commerce-support/src vendor/aiarmada/chip/src -name feature.json -type f -delete
      php artisan package:discover --ansi
      php artisan list --raw > artisan-production-commands.txt
      grep -q '^commerce:install ' artisan-production-commands.txt
      php <<'PHP'
<?php
require "vendor/autoload.php"; if (!class_exists(AIArmada\CommerceSupport\SupportServiceProvider::class) || Composer\InstalledVersions::isInstalled("aiarmada/dune") || Composer\InstalledVersions::isInstalled("laravel/boost")) { exit(1); }
PHP
      php artisan config:cache
      php artisan config:clear
    fi
    echo "PASS: $mode"
  ) 2>&1 | tee "$evidence_dir/consumer-$mode.txt"
  status=$?
  if [[ "$status" != 0 ]]; then
    failures=$((failures + 1))
    echo "FAIL: $mode ($status)"
  fi
done
set -e
test "$failures" -eq 0
