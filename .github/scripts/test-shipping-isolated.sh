#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
workspace="$(mktemp -d)"
trap 'rm -rf "$workspace"' EXIT

jq -n --arg path "$root/packages/*" \
    --arg framework "$(jq -r '."require-dev"["laravel/framework"]' "$root/composer.json")" \
    --arg testbench "$(jq -r '."require-dev"["orchestra/testbench"]' "$root/composer.json")" \
    --arg phpunit "$(jq -r '(.packages + .["packages-dev"])[] | select(.name == "phpunit/phpunit") | .version' "$root/composer.lock")" \
    --arg paratest "$(jq -r '(.packages + .["packages-dev"])[] | select(.name == "brianium/paratest") | .version' "$root/composer.lock")" \
    '{
        "name": "aiarmada/shipping-isolation-test",
        "require": {
            "php": "^8.6",
            "ext-intl": "*",
            "ext-pdo_pgsql": "*",
            "aiarmada/shipping": "dev-main",
            "laravel/framework": $framework,
            "orchestra/testbench": $testbench,
            "phpunit/phpunit": $phpunit,
            "brianium/paratest": $paratest
        },
        "repositories": [{
            "type": "path",
            "url": $path,
            "options": {
                "symlink": false,
                "versions": {
                    "aiarmada/shipping": "dev-main",
                    "aiarmada/commerce-support": "dev-main"
                }
            }
        }],
        "minimum-stability": "dev",
        "prefer-stable": true
    }' > "$workspace/composer.json"

composer --working-dir="$workspace" update --prefer-dist --no-interaction --no-progress --no-scripts

cd "$workspace"
vendor/bin/paratest --processes=1 --no-configuration --bootstrap vendor/autoload.php --fail-on-skipped --fail-on-risky "$root/tests/isolated/ShippingWithoutOrdersTest.php"
