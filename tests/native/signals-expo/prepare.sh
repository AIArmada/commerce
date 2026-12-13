#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd)"
target="$1"
npx --yes create-expo-app@latest "$target" --template blank-typescript@58 --no-install
cd "$target"
npm install
npx expo install expo-sqlite expo-secure-store expo-crypto expo-application expo-network expo-build-properties
sdk_source="$(mktemp -d "$target/../signals-sdk.XXXXXX")"
trap 'rm -rf "$sdk_source"' EXIT
cp "$root"/packages/signals/resources/js/{mobile.ts,transport.js,transport.d.ts,expo.ts,package.json,tsconfig.json,build.mjs} "$sdk_source/"
(cd "$sdk_source" && npm install --ignore-scripts --no-audit --no-fund)
cp "$sdk_source/package-lock.json" sdk-build-lock.json
mkdir -p "$sdk_source/dist"
touch "$sdk_source/dist/stale.js"
(cd "$sdk_source" && npm run build)
if ! (cd "$sdk_source" && npm pack --json --pack-destination "$target") > sdk-pack.json; then
    cat sdk-pack.json
    exit 1
fi
test ! -e "$sdk_source/dist/stale.js"
git -C "$root" rev-parse HEAD > sdk-source-revision.txt
package_file="$(node -p 'JSON.parse(require("node:fs").readFileSync("sdk-pack.json", "utf8"))[0].filename')"
npm install --no-audit --no-fund "$target/$package_file"
rm -rf "$sdk_source"
trap - EXIT
cp "$root/tests/native/signals-expo/App.tsx" App.tsx
node <<'NODE'
const fs = require('node:fs');
const config = JSON.parse(fs.readFileSync('app.json', 'utf8'));
config.expo.name = 'Signals Native';
config.expo.slug = 'signals-native';
config.expo.ios = { ...config.expo.ios, bundleIdentifier: 'com.aiarmada.signals.nativecheck', infoPlist: { ...config.expo.ios?.infoPlist, NSAppTransportSecurity: { NSAllowsArbitraryLoads: true } } };
config.expo.android = { ...config.expo.android, package: 'com.aiarmada.signals.nativecheck' };
config.expo.plugins = [['expo-sqlite', { useSQLCipher: true }], 'expo-secure-store', ['expo-build-properties', { android: { usesCleartextTraffic: true } }]];
fs.writeFileSync('app.json', JSON.stringify(config, null, 2));
const pkg = JSON.parse(fs.readFileSync('package.json', 'utf8'));
pkg.expo = { ...pkg.expo, autolinking: { android: { buildFromSource: ['expo-sqlite'] }, ios: { buildFromSource: ['expo-sqlite'] } } };
fs.writeFileSync('package.json', JSON.stringify(pkg, null, 2));
NODE
npx tsc --noEmit
