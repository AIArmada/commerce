import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../../packages/filament-signals/resources/js/heatmaps.js', import.meta.url), 'utf8');

function loadHeatmaps() {
    const listeners = new Map();
    const document = {
        readyState: 'complete',
        documentElement: {},
        querySelectorAll() { return []; },
        addEventListener(type, listener) {
            listeners.set(type, listener);
        },
    };
    const window = {
        addEventListener() {},
        requestAnimationFrame(callback) { callback(); },
    };
    const context = { window, document, console, setTimeout, clearTimeout };
    vm.runInNewContext(source, context);
    return window.SignalsHeatmaps;
}

test('maps heatmap points to visible desktop and mobile canvas coordinates and bounds palette', () => {
    const heatmaps = loadHeatmaps();
    assert.ok(heatmaps);

    const desktop = heatmaps.projectPoint({ centerX: 720, centerY: 900 }, 0.5, 100, 50);
    assert.equal(desktop.x, 260);
    assert.equal(desktop.y, 400);
    const mobile = heatmaps.projectPoint({ centerX: 195, centerY: 422 }, 390 / 780, 12, 24);
    assert.equal(mobile.x, 85.5);
    assert.equal(mobile.y, 187);

    assert.deepEqual([...heatmaps.paletteColor(0)], [37, 99, 235]);
    assert.deepEqual([...heatmaps.paletteColor(0.5)], Array.from(heatmaps.paletteColor(0.5)));
    assert.deepEqual([...heatmaps.paletteColor(1)], [239, 68, 68]);
    assert.deepEqual([...heatmaps.paletteColor(-5)], [...heatmaps.paletteColor(0)]);
    assert.deepEqual([...heatmaps.paletteColor(5)], [...heatmaps.paletteColor(1)]);

    assert.doesNotThrow(() => heatmaps.sync());
    assert.doesNotThrow(() => heatmaps.selectElement('hero-explore-collection'));
});

test('projects scroll bands onto scaled image height and skips suppressed bands', () => {
    const heatmaps = loadHeatmaps();
    assert.ok(heatmaps.projectScrollBand);
    assert.ok(heatmaps.scrollBandAlpha);

    const first = heatmaps.projectScrollBand({ startBp: 0, endBp: 500, reachPercent: 100, suppressed: false }, 1800, 0.5, 100);
    assert.equal(first.y, -100);
    assert.equal(first.height, 45);
    assert.equal(first.intensity, 1);

    const lastVisible = heatmaps.projectScrollBand({ startBp: 5500, endBp: 6000, reachPercent: 100, suppressed: false }, 1800, 0.5, 100);
    assert.ok(Math.abs(lastVisible.y - 395) < 1e-9);
    assert.equal(lastVisible.height, 45);

    const partial = heatmaps.projectScrollBand({ startBp: 9500, endBp: 10000, reachPercent: 60, suppressed: false }, 1800, 0.5, 100);
    assert.ok(Math.abs(partial.y - 755) < 1e-9);
    assert.equal(partial.intensity, 0.6);

    const mobile = heatmaps.projectScrollBand({ startBp: 5000, endBp: 5500, reachPercent: 50, suppressed: false }, 3600, 390 / 780, 24);
    assert.ok(Math.abs(mobile.y - 876) < 1e-9);
    assert.equal(mobile.height, 90);

    assert.equal(heatmaps.projectScrollBand({ startBp: 6000, endBp: 6500, reachPercent: null, suppressed: true }, 1800, 0.5, 100), null);
    assert.equal(heatmaps.projectScrollBand({ startBp: 6000, endBp: 6500, suppressed: true }, 1800, 0.5, 100), null);
    assert.equal(heatmaps.projectScrollBand({ startBp: 0, endBp: 500, reachPercent: null, suppressed: false }, 1800, 0.5, 100), null);

    assert.equal(heatmaps.scrollBandAlpha(1, 1), 0.73);
    assert.equal(heatmaps.scrollBandAlpha(0, 1), 0.18);
    assert.equal(heatmaps.scrollBandAlpha(1, 0), 0);
    assert.equal(heatmaps.scrollBandAlpha(1, 0.5), 0.365);
    assert.equal(heatmaps.scrollBandAlpha(5, 5), 0.73);
    assert.ok(heatmaps.scrollBandAlpha(-1, 1) >= 0);

    assert.deepEqual([...heatmaps.paletteColor(partial.intensity)], [...heatmaps.paletteColor(0.6)]);
});
