<?php

declare(strict_types=1);

use AIArmada\Addressing\GooglePlaces\GooglePlaceIdentity;
use AIArmada\CommerceSupport\Persistence\CacheVersionStore;
use AIArmada\CommerceSupport\Persistence\VersionedCache;
use AIArmada\CommerceSupport\Support\CompositeComponents;
use AIArmada\CommerceSupport\Support\CrossConnectionTransaction;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use AIArmada\CommerceSupport\Support\StringSimilarity;
use AIArmada\CommerceSupport\Targeting\Context\EnvironmentContext;
use AIArmada\CommerceSupport\Traits\HasLanguages;
use AIArmada\Jnt\Enums\ScanTypeCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

it('maps every J&T scan type code to its established category', function (ScanTypeCode $code, string $category): void {
    expect($code->getCategory())->toBe($category);
})->with([
    'picked up from cargo' => [ScanTypeCode::PICKED_UP_FROM_CARGO, 'Cargo/Customs'],
    'customs clearance in process' => [ScanTypeCode::CUSTOMS_CLEARANCE_IN_PROCESS, 'Cargo/Customs'],
    'customs clearance' => [ScanTypeCode::CUSTOMS_CLEARANCE, 'Cargo/Customs'],
    'delivered to hub' => [ScanTypeCode::DELIVERED_TO_HUB, 'Cargo/Customs'],
    'package inbound' => [ScanTypeCode::PACKAGE_INBOUND, 'Cargo/Customs'],
    'center inbound' => [ScanTypeCode::CENTER_INBOUND, 'Cargo/Customs'],
    'parcel pickup' => [ScanTypeCode::PARCEL_PICKUP, 'Normal Flow'],
    'outbound scan' => [ScanTypeCode::OUTBOUND_SCAN, 'Normal Flow'],
    'arrival' => [ScanTypeCode::ARRIVAL, 'Normal Flow'],
    'delivery scan' => [ScanTypeCode::DELIVERY_SCAN, 'Normal Flow'],
    'parcel signed' => [ScanTypeCode::PARCEL_SIGNED, 'Normal Flow'],
    'problematic scanning' => [ScanTypeCode::PROBLEMATIC_SCANNING, 'Problems/Returns'],
    'return scan' => [ScanTypeCode::RETURN_SCAN, 'Problems/Returns'],
    'return sign' => [ScanTypeCode::RETURN_SIGN, 'Problems/Returns'],
    'collected' => [ScanTypeCode::COLLECTED, 'Terminal States'],
    'damage parcel' => [ScanTypeCode::DAMAGE_PARCEL, 'Terminal States'],
    'lost parcel' => [ScanTypeCode::LOST_PARCEL, 'Terminal States'],
    'dispose parcel' => [ScanTypeCode::DISPOSE_PARCEL, 'Terminal States'],
    'reject parcel' => [ScanTypeCode::REJECT_PARCEL, 'Terminal States'],
    'customs confiscated' => [ScanTypeCode::CUSTOMS_CONFISCATED, 'Terminal States'],
    'exceed life cycle' => [ScanTypeCode::EXCEED_LIFE_CYCLE, 'Terminal States'],
    'crossborder dispose' => [ScanTypeCode::CROSSBORDER_DISPOSE, 'Terminal States'],
    'collected alt' => [ScanTypeCode::COLLECTED_ALT, 'Terminal States'],
]);

it('scores string similarity for empty identical and disjoint inputs', function (): void {
    expect(StringSimilarity::score('', 'abc'))->toBe(0.0)
        ->and(StringSimilarity::score('abc', ''))->toBe(0.0)
        ->and(StringSimilarity::score('abc', 'abc'))->toBe(1.0)
        ->and(StringSimilarity::score('abc', 'xyz'))->toBe(0.0);
});

it('fails closed when a custom DNS resolver returns non-string addresses', function (): void {
    $poisoned = new PublicHttpUrlGuard(static fn (string $host): array => [123, null, '93.184.216.34']);
    $clean = new PublicHttpUrlGuard(static fn (string $host): array => ['93.184.216.34']);

    expect($poisoned->isAllowed('https://example.com/hooks'))->toBeFalse()
        ->and($clean->isAllowed('https://example.com/hooks'))->toBeTrue();
});

it('extracts decimal cids from Google Maps urls and returns empty for unmatched urls', function (): void {
    expect(GooglePlaceIdentity::cidsFromGoogleMapsUrl('https://www.google.com/maps/place/Test/!1s0x1:0x1a'))
        ->toBe(['26'])
        ->and(GooglePlaceIdentity::cidsFromGoogleMapsUrl('https://www.google.com/maps/place/Test/'))
        ->toBe([])
        ->and(GooglePlaceIdentity::cidsFromGoogleMapsUrl('https://example.com/!1s0x1:0x1a'))
        ->toBe([]);
});

it('reads proxy headers only when proxy headers are trusted', function (): void {
    $request = Request::create('https://example.com/', 'GET', [], [], [], [
        'HTTP_CF_IPCOUNTRY' => 'US',
        'HTTP_X_CHANNEL' => 'mobile',
    ]);

    config()->set('commerce-support.targeting.trust_proxy_headers', true);

    $trusted = EnvironmentContext::fromRequest($request);

    expect($trusted->country)->toBe('US')
        ->and($trusted->channel)->toBe('mobile');

    config()->set('commerce-support.targeting.trust_proxy_headers', false);

    $untrusted = EnvironmentContext::fromRequest($request);

    expect($untrusted->country)->toBeNull()
        ->and($untrusted->channel)->toBe('web');
});

it('expands composite quantities and rejects non-positive expansion', function (): void {
    $components = [[
        'product_id' => 'product-1',
        'variant_id' => null,
        'inventoryable_type' => 'product',
        'inventoryable_id' => 'product-1',
        'quantity' => 3,
        'sku' => 'SKU-1',
        'name' => 'Component',
        'weight' => null,
        'dimensions' => null,
        'requires_shipping' => true,
        'tracks_inventory' => true,
    ]];

    expect(CompositeComponents::expand($components, 2)[0]['quantity'])->toBe(6)
        ->and(fn (): array => CompositeComponents::expand($components, 0))
        ->toThrow(InvalidArgumentException::class);
});

it('reindexes languages when adding a language to an associative list', function (): void {
    $model = new class extends Model
    {
        use HasLanguages;

        protected $guarded = [];

        protected $casts = ['languages' => 'array'];

        public $timestamps = false;

        public function save(array $options = []): bool
        {
            return true;
        }
    };

    $model->forceFill(['languages' => ['x' => 'en', 'y' => 'fr']]);
    $model->addLanguage('de');

    expect($model->languages)->toBe(['en', 'fr', 'de']);

    $model->addLanguage('en');

    expect($model->languages)->toBe(['en', 'fr', 'de']);
});

it('runs cross-connection work on the same connection and propagates failures', function (): void {
    $connection = DB::connection();
    $transactions = new CrossConnectionTransaction;

    expect($transactions->run($connection, $connection, static fn (): int => 42))->toBe(42)
        ->and(fn (): mixed => $transactions->run($connection, $connection, static function (): void {
            throw new RuntimeException('Work failed.');
        }))->toThrow(RuntimeException::class, 'Work failed.');
});

it('remembers integers through the versioned cache', function (): void {
    $cache = new VersionedCache(new CacheVersionStore);
    $calls = 0;
    $resolver = static function () use (&$calls): int {
        $calls++;

        return 7;
    };

    expect($cache->rememberInt('test:type-boundary', 'counter', 60, $resolver))->toBe(7)
        ->and($cache->rememberInt('test:type-boundary', 'counter', 60, $resolver))->toBe(7)
        ->and($calls)->toBe(1);
});
