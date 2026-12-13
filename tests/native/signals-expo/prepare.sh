#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd)"
target="$1"
npx --yes create-expo-app@latest "$target" --template blank-typescript@58 --no-install
cd "$target"
npm install
npx expo install expo-sqlite expo-secure-store expo-crypto expo-application expo-network
mkdir -p sdk
cp "$root"/packages/signals/resources/js/{mobile.ts,transport.js,transport.d.ts,expo.ts} sdk/
cp "$root/tests/native/signals-expo/App.tsx" App.tsx
node <<'NODE'
const fs = require('node:fs');
const config = JSON.parse(fs.readFileSync('app.json', 'utf8'));
config.expo.name = 'Signals Native';
config.expo.slug = 'signals-native';
config.expo.ios = { ...config.expo.ios, bundleIdentifier: 'com.aiarmada.signals.nativecheck' };
config.expo.android = { ...config.expo.android, package: 'com.aiarmada.signals.nativecheck' };
config.expo.plugins = [['expo-sqlite', { useSQLCipher: true }], 'expo-secure-store'];
fs.writeFileSync('app.json', JSON.stringify(config, null, 2));
const pkg = JSON.parse(fs.readFileSync('package.json', 'utf8'));
pkg.expo = { ...pkg.expo, autolinking: { android: { buildFromSource: ['expo-sqlite'] }, ios: { buildFromSource: ['expo-sqlite'] } } };
fs.writeFileSync('package.json', JSON.stringify(pkg, null, 2));
NODE
npx tsc --noEmit
