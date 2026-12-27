<?php

declare(strict_types=1);

use AIArmada\AffiliateNetwork\Contracts\CreatorPostbackTransport;
use AIArmada\AffiliateNetwork\Data\CreatorPostbackResponse;
use AIArmada\AffiliateNetwork\Data\LegStatus;
use AIArmada\AffiliateNetwork\Data\PostbackDeliveryStatus;
use AIArmada\AffiliateNetwork\Data\PostbackEventType;
use AIArmada\AffiliateNetwork\Drivers\HttpCreatorPostbackDriver;
use AIArmada\AffiliateNetwork\Events\ConversionAdjusted;
use AIArmada\AffiliateNetwork\Events\ConversionLocked;
use AIArmada\AffiliateNetwork\Events\ConversionReversed;
use AIArmada\AffiliateNetwork\Features\Attribution\Models\AffiliateOfferLink;
use AIArmada\AffiliateNetwork\Features\Catalog\Models\AffiliateOffer;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\AdjustConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\LockMaturedLegs;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\PostConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Actions\ReverseConversionLeg;
use AIArmada\AffiliateNetwork\Features\Ledger\Models\NetworkConversionLeg;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\ConfigureCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeleteCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\DeliverCreatorPostback;
use AIArmada\AffiliateNetwork\Features\Postbacks\Actions\EnqueueCreatorPostbacks;
use AIArmada\AffiliateNetwork\Features\Postbacks\Api\PostbacksApi;
use AIArmada\AffiliateNetwork\Features\Postbacks\EntryPoints\Jobs\DeliverCreatorPostbackJob;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackDelivery;
use AIArmada\AffiliateNetwork\Features\Postbacks\Models\CreatorPostbackEndpoint;
use AIArmada\AffiliateNetwork\Features\Sites\Models\AffiliateSite;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\PublicHttpUrlGuard;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

final class RecordingPostbackTransport implements CreatorPostbackTransport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>}> */
    public array $sent = [];

    public ?Closure $onSend = null;

    public CreatorPostbackResponse $response;

    public function __construct(?CreatorPostbackResponse $response = null)
    {
        $this->response = $response ?? new CreatorPostbackResponse(true, 200);
    }

    public function send(string $method, string $url, array $headers = [], ?array $body = null): CreatorPostbackResponse
    {
        if ($this->onSend !== null) {
            ($this->onSend)();
        }

        $this->sent[] = ['method' => $method, 'url' => $url, 'headers' => $headers];

        return $this->response;
    }
}

function postbackAffiliate(): Affiliate
{
    return Affiliate::create([
        'code' => 'PST' . uniqid(),
        'handle' => 'postback-' . uniqid(),
        'name' => 'Postback Affiliate',
        'status' => 'active',
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
    ]);
}

function postbackOffer(): AffiliateOffer
{
    $site = AffiliateSite::factory()->verified()->create(['domain' => 'pb-' . uniqid() . '.example']);

    return AffiliateOffer::factory()->published()->forSite($site)->create([
        'rate_base_bp' => 1000,
        'currency' => 'MYR',
        'requires_approval' => false,
    ]);
}

describe('power feature: creator S2S postbacks', function (): void {
    test('configuring an endpoint stores encrypted secrets and events', function (): void {
        $affiliate = postbackAffiliate();

        $endpoint = app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}&sub={sub1}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value, PostbackEventType::ConversionReversed->value],
            'signing_secret' => 'shhh',
        ]);

        expect($endpoint->events)->toBe(['conversion.recorded', 'conversion.reversed'])
            ->and($endpoint->signing_secret_encrypted)->not->toBe('shhh')
            ->and(decrypt($endpoint->signing_secret_encrypted))->toBe('shhh');
    });

    test('creator postbacks are only manageable by the affiliate owner', function (): void {
        config(['affiliate-network.owner.enabled' => true, 'affiliates.owner.enabled' => true]);
        $creator = User::factory()->create();
        $other = User::factory()->create();
        $affiliate = OwnerContext::withOwner($creator, fn () => postbackAffiliate());
        $api = app(PostbacksApi::class);
        $data = [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ];
        $endpoint = OwnerContext::withOwner($creator, fn () => app(ConfigureCreatorPostback::class)->execute($affiliate->id, $data));
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create(['leg_id' => fake()->uuid()]);

        OwnerContext::withOwner($other, function () use ($api, $affiliate, $endpoint, $delivery, $data): void {
            expect($api->endpointsFor($affiliate->id, null, PostbackEventType::ConversionRecorded))->toBe([])
                ->and($api->deliveryStatus($delivery->id))->toBeNull()
                ->and(fn () => $api->configure($affiliate->id, $data))->toThrow(AuthorizationException::class)
                ->and(fn () => $api->update($endpoint->id, $affiliate->id, $data))->toThrow(AuthorizationException::class)
                ->and(fn () => $api->retry($delivery->id))->toThrow(AuthorizationException::class)
                ->and(fn () => $api->delete($endpoint->id))->toThrow(AuthorizationException::class)
                ->and(fn () => $api->redriveStuckDeliveries())->toThrow(AuthorizationException::class);
        });

        OwnerContext::withOwner($creator, function () use ($api, $affiliate, $delivery): void {
            expect($api->endpointsFor($affiliate->id, null, PostbackEventType::ConversionRecorded))->toHaveCount(1)
                ->and($api->deliveryStatus($delivery->id))->not->toBeNull();
        });
    });

    test('updating a template preserves disabled state and offer restrictions unless explicitly changed', function (): void {
        $affiliate = postbackAffiliate();
        $offer = postbackOffer();
        $action = app(ConfigureCreatorPostback::class);
        $data = [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ];
        $endpoint = $action->execute($affiliate->id, $data + ['offer_id' => $offer->id, 'is_active' => false]);
        $data['url_template'] = 'https://creator.example/changed?leg={leg_id}';
        $updated = $action->execute($affiliate->id, $data, $endpoint->id);
        expect($updated->is_active)->toBeFalse()
            ->and($updated->offer_id)->toBe($offer->id);

        $updated = $action->execute($affiliate->id, $data + ['offer_id' => null, 'is_active' => true], $endpoint->id);
        expect($updated->is_active)->toBeTrue()->and($updated->offer_id)->toBeNull();
    });

    test('oversized expanded URLs do not block other endpoints', function (): void {
        Queue::fake();
        $affiliate = postbackAffiliate();
        $offer = postbackOffer();
        foreach ([str_repeat('{leg_id}', 70), '{leg_id}'] as $tokens) {
            app(ConfigureCreatorPostback::class)->execute($affiliate->id, [
                'url_template' => 'https://creator.example/pb?leg=' . $tokens,
                'http_method' => 'POST',
                'events' => [PostbackEventType::ConversionRecorded->value],
            ]);
        }

        $leg = app(PostConversionLeg::class)->execute(
            offerId: $offer->id,
            affiliateId: $affiliate->id,
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'LONG-URL',
            externalCommission: externalNetworkCommission($offer->id, 'LONG-URL', 1000, 'MYR'),
        );

        expect(app(EnqueueCreatorPostbacks::class)->execute($leg->toSnapshot(), PostbackEventType::ConversionRecorded))->toBe(1)
            ->and(CreatorPostbackDelivery::query()->sole()->resolved_url)->toBe('https://creator.example/pb?leg=' . $leg->id);
        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);
    });

    test('enqueue resolves macros with rawurlencode and enqueues a delivery job', function (): void {
        Queue::fake();

        $affiliate = postbackAffiliate();
        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}&sub={sub1}&ref={external_reference}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        $offer = postbackOffer();
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'ORDER & CO',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'ORDER & CO', 1000, 'MYR'),
            subId: 'bio link',
        );

        $enqueued = app(EnqueueCreatorPostbacks::class)->execute($leg->toSnapshot(), PostbackEventType::ConversionRecorded);

        $delivery = CreatorPostbackDelivery::query()->sole();

        expect($enqueued)->toBe(1)
            ->and($delivery->status)->toBe(PostbackDeliveryStatus::Pending)
            ->and($delivery->resolved_url)->toContain('sub=bio%20link')
            ->and($delivery->resolved_url)->toContain('ref=ORDER%20%26%20CO');

        Queue::assertPushed(DeliverCreatorPostbackJob::class);
    });

    test('enqueue is idempotent per endpoint, leg and event', function (): void {
        Queue::fake();

        $affiliate = postbackAffiliate();
        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        $offer = postbackOffer();
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'IDEMPOTENT-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'IDEMPOTENT-1', 1000, 'MYR'),
        );

        $snapshot = $leg->toSnapshot();
        app(EnqueueCreatorPostbacks::class)->execute($snapshot, PostbackEventType::ConversionRecorded);
        $second = app(EnqueueCreatorPostbacks::class)->execute($snapshot, PostbackEventType::ConversionRecorded);

        expect($second)->toBe(0)
            ->and(CreatorPostbackDelivery::query()->count())->toBe(1);
    });

    test('delivery signs the resolved url with HMAC-SHA256 and marks delivered', function (): void {
        $affiliate = postbackAffiliate();
        $endpoint = app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value],
            'signing_secret' => 'top-secret',
        ]);

        $offer = postbackOffer();
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'SIGN-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'SIGN-1', 1000, 'MYR'),
        );

        Queue::fake();
        app(EnqueueCreatorPostbacks::class)->execute($leg->toSnapshot(), PostbackEventType::ConversionRecorded);
        $delivery = CreatorPostbackDelivery::query()->sole();

        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $delivered = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

        expect($delivered->status)->toBe(PostbackDeliveryStatus::Delivered)
            ->and($delivered->http_status)->toBe(200)
            ->and($transport->sent)->toHaveCount(1)
            ->and($transport->sent[0]['headers']['X-Affiliate-Network-Signature'])
            ->toBe(hash_hmac('sha256', (string) $delivery->resolved_url, 'top-secret'));
    });

    test('delivery does not contact a disabled endpoint', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => false]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create();
        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $result = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

        expect($result->status)->toBe(PostbackDeliveryStatus::Failed)
            ->and($result->last_error)->toBe('endpoint_disabled')
            ->and($transport->sent)->toBe([]);
    });

    test('delivery does not contact an endpoint after postbacks are disabled globally', function (): void {
        config()->set('affiliate-network.creator_postbacks.enabled', false);

        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create();
        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $result = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

        expect($result->status)->toBe(PostbackDeliveryStatus::Failed)
            ->and($result->last_error)->toBe('endpoint_disabled')
            ->and($transport->sent)->toBe([]);
    });

    test('delivery fails closed when its configured signing secret cannot be decrypted', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->create([
            'is_active' => true,
            'signing_secret_encrypted' => 'invalid-ciphertext',
        ]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create();
        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $result = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

        expect($result->status)->toBe(PostbackDeliveryStatus::Failed)
            ->and($result->last_error)->toBe('signing_secret_invalid')
            ->and($transport->sent)->toBe([]);
    });

    test('failed deliveries record the error and retry status', function (): void {
        $affiliate = postbackAffiliate();
        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        $offer = postbackOffer();
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'FAIL-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'FAIL-1', 1000, 'MYR'),
        );

        Queue::fake();
        app(EnqueueCreatorPostbacks::class)->execute($leg->toSnapshot(), PostbackEventType::ConversionRecorded);
        $delivery = CreatorPostbackDelivery::query()->sole();

        app()->instance(CreatorPostbackTransport::class, new RecordingPostbackTransport(new CreatorPostbackResponse(false, 500, 'http_500')));

        expect(fn () => app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey()))
            ->toThrow(RuntimeException::class);

        $fresh = $delivery->fresh();

        expect($fresh->status)->toBe(PostbackDeliveryStatus::Failed)
            ->and($fresh->http_status)->toBe(500)
            ->and($fresh->attempts)->toBe(1);
    });

    test('deleting an endpoint removes its deliveries', function (): void {
        $affiliate = postbackAffiliate();
        $endpoint = app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'POST',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create();

        app(DeleteCreatorPostback::class)->execute((string) $endpoint->getKey());

        expect(CreatorPostbackEndpoint::query()->whereKey($endpoint->getKey())->exists())->toBeFalse()
            ->and(CreatorPostbackDelivery::query()->where('endpoint_id', $endpoint->getKey())->exists())->toBeFalse();
    });

    test('the SSRF guard rejects a private-host postback endpoint on delivery', function (): void {
        $affiliate = postbackAffiliate();
        $endpoint = app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'http://169.254.169.254/latest/meta-data/{leg_id}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        $offer = postbackOffer();
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'SSRF-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'SSRF-1', 1000, 'MYR'),
        );

        Queue::fake();
        app(EnqueueCreatorPostbacks::class)->execute($leg->toSnapshot(), PostbackEventType::ConversionRecorded);
        $delivery = CreatorPostbackDelivery::query()->sole();

        $guard = new PublicHttpUrlGuard(static fn (string $host): array => ['93.184.216.34']);
        app()->instance(PublicHttpUrlGuard::class, $guard);

        $result = (new HttpCreatorPostbackDriver($guard))->send('GET', (string) $delivery->resolved_url);

        expect($result->successful)->toBeFalse()
            ->and($result->error)->toBe('transport_failed');
    });
});

describe('power feature: dynamic sub id passthrough', function (): void {
    test('conversion legs carry click-time sub ids through to the postback macros', function (): void {
        Queue::fake();

        $affiliate = postbackAffiliate();
        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?sub1={sub1}&sub2={sub2}&sub3={sub3}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionRecorded->value],
        ]);

        $offer = postbackOffer();
        $link = AffiliateOfferLink::factory()
            ->forOffer($offer)
            ->forAffiliateId((string) $affiliate->getKey())
            ->create();

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'SUBS-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'SUBS-1', 1000, 'MYR'),
            linkId: (string) $link->getKey(),
            linkCode: $link->link->slug,
            subId: 'creator-a',
            subId2: 'stories',
            subId3: 'hero',
        );

        expect($leg->sub_id)->toBe('creator-a')
            ->and($leg->sub_id_2)->toBe('stories')
            ->and($leg->sub_id_3)->toBe('hero');

        app(EnqueueCreatorPostbacks::class)->execute($leg->toSnapshot(), PostbackEventType::ConversionRecorded);

        $delivery = CreatorPostbackDelivery::query()->sole();

        expect($delivery->resolved_url)->toContain('sub1=creator-a')
            ->and($delivery->resolved_url)->toContain('sub2=stories')
            ->and($delivery->resolved_url)->toContain('sub3=hero');
    });

    test('a leg that was posted directly records status Posted for postback events', function (): void {
        $offer = postbackOffer();
        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) postbackAffiliate()->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'STATUS-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'STATUS-1', 1000, 'MYR'),
        );

        expect($leg->status)->toBe(LegStatus::Posted)
            ->and(NetworkConversionLeg::query()->where('external_reference', 'STATUS-1')->exists())->toBeTrue();
    });
});

test('an active delivery lease blocks overlapping transport attempts', function (): void {
    $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
    $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
        'status' => PostbackDeliveryStatus::Pending,
        'attempt_token' => (string) Str::uuid(),
        'lease_expires_at' => now()->addMinutes(5),
    ]);

    $transport = new RecordingPostbackTransport;
    app()->instance(CreatorPostbackTransport::class, $transport);

    expect(fn () => app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey()))
        ->toThrow(RuntimeException::class, 'already in progress')
        ->and($transport->sent)->toBe([]);
});

test('a stale delivery finalization cannot overwrite a newer attempt', function (): void {
    $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
    $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
        'status' => PostbackDeliveryStatus::Pending,
    ]);

    $transport = new class implements CreatorPostbackTransport
    {
        public function send(string $method, string $url, array $headers = [], ?array $body = null): CreatorPostbackResponse
        {
            $deliveryId = request()->attributes->get('delivery_id');

            CreatorPostbackDelivery::query()->whereKey($deliveryId)->update([
                'attempt_token' => 'newer-attempt',
                'lease_expires_at' => now()->addMinutes(5),
            ]);

            return new CreatorPostbackResponse(true, 200);
        }
    };

    request()->attributes->set('delivery_id', (string) $delivery->getKey());
    app()->instance(CreatorPostbackTransport::class, $transport);

    $result = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

    expect($result->status)->toBe(PostbackDeliveryStatus::Pending)
        ->and($result->attempt_token)->toBe('newer-attempt');
});

test('configuration rejects an unknown offer reference', function (): void {
    $affiliate = postbackAffiliate();

    expect(fn () => app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
        'offer_id' => (string) Str::uuid(),
        'url_template' => 'https://creator.example/pb?leg={leg_id}',
        'http_method' => 'GET',
        'events' => [PostbackEventType::ConversionRecorded->value],
    ]))->toThrow(RuntimeException::class, 'does not exist');
});

describe('creator postback queue recovery', function (): void {
    test('the delivery job defers to an active lease instead of burning retries', function (): void {
        Queue::fake();

        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Pending,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->addMinutes(5),
            'attempts' => 1,
        ]);

        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $queueJob = Mockery::mock(JobContract::class);
        $queueJob->shouldReceive('delete')->once()->andReturnTrue();

        $job = new DeliverCreatorPostbackJob((string) $delivery->getKey());
        $job->setJob($queueJob);
        $job->onQueue('postbacks-deferred')->onConnection('sync');
        $job->handle(app(DeliverCreatorPostback::class));

        expect($transport->sent)->toBe([])
            ->and($delivery->fresh()->status)->toBe(PostbackDeliveryStatus::Pending)
            ->and($delivery->fresh()->attempts)->toBe(1)
            ->and($job->tries)->toBe(3);

        Queue::assertPushed(DeliverCreatorPostbackJob::class, fn (DeliverCreatorPostbackJob $pushed): bool => $pushed->deliveryId === (string) $delivery->getKey()
            && $pushed->queue === 'postbacks-deferred'
            && $pushed->connection === 'sync'
            && is_numeric($pushed->delay)
            && (int) $pushed->delay > 0);
        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);
    });

    test('manual retry revives a delivery whose attempts were exhausted', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->forAffiliateId(postbackAffiliate()->id)->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 3,
            'last_error' => 'transport_failed',
        ]);

        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        expect(app(PostbacksApi::class)->retry((string) $delivery->getKey()))->toBe(PostbackDeliveryStatus::Delivered)
            ->and($transport->sent)->toHaveCount(1)
            ->and($delivery->fresh()->status)->toBe(PostbackDeliveryStatus::Delivered);
    });

    test('manual retry does not reset or claim a delivery under an active lease', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->forAffiliateId(postbackAffiliate()->id)->create(['is_active' => true]);
        $token = (string) Str::uuid();
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 3,
            'attempt_token' => $token,
            'lease_expires_at' => now()->addMinutes(5),
            'last_error' => 'transport_failed',
        ]);

        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        expect(app(PostbacksApi::class)->retry((string) $delivery->getKey()))->toBe(PostbackDeliveryStatus::Failed)
            ->and($transport->sent)->toBe([])
            ->and($delivery->fresh()->attempts)->toBe(3)
            ->and($delivery->fresh()->attempt_token)->toBe($token);
    });

    test('the scheduler redrives stuck undispatched, crashed-claim and lost-retry deliveries only', function (): void {
        Queue::fake();

        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);

        $staleDelivery = static function (array $attributes) use ($endpoint): CreatorPostbackDelivery {
            $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create($attributes);
            $delivery->forceFill([
                'created_at' => CarbonImmutable::now()->subHour(),
                'updated_at' => CarbonImmutable::now()->subHour(),
            ])->save();

            return $delivery;
        };

        $stuck = $staleDelivery([
            'status' => PostbackDeliveryStatus::Pending,
            'attempts' => 0,
        ]);

        CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Pending,
            'attempts' => 0,
        ]);

        $crashed = $staleDelivery([
            'status' => PostbackDeliveryStatus::Pending,
            'attempts' => 2,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->subMinutes(10),
        ]);

        $failedClaim = $staleDelivery([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 2,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->subMinutes(10),
            'last_error' => null,
        ]);

        $lostRetry = $staleDelivery([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 1,
            'last_error' => 'transport_failed',
        ]);

        $nullErrorRetry = $staleDelivery([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 1,
            'last_error' => null,
        ]);

        $finalClaim = $staleDelivery([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 3,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->subMinutes(10),
            'last_error' => null,
        ]);

        $staleDelivery([
            'status' => PostbackDeliveryStatus::Pending,
            'attempts' => 1,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->addMinutes(5),
        ]);

        foreach (['endpoint_missing', 'endpoint_disabled', 'signing_secret_invalid'] as $terminalError) {
            $staleDelivery([
                'status' => PostbackDeliveryStatus::Failed,
                'attempts' => 1,
                'lease_expires_at' => now()->subMinutes(10),
                'last_error' => $terminalError,
            ]);
        }

        $staleDelivery([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 3,
            'last_error' => 'transport_failed',
        ]);

        $staleDelivery([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 3,
            'last_error' => 'max_attempts_exhausted',
        ]);

        app(LockMaturedLegs::class)->execute();

        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 6);

        foreach ([$stuck, $crashed, $failedClaim, $lostRetry, $nullErrorRetry, $finalClaim] as $eligible) {
            Queue::assertPushed(DeliverCreatorPostbackJob::class, fn (DeliverCreatorPostbackJob $pushed): bool => $pushed->deliveryId === (string) $eligible->getKey());
        }

        app(LockMaturedLegs::class)->execute();

        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 6);
    });

    test('a claimed retry is canonically pending and a crash after claim recovers exactly once', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 1,
            'last_error' => 'transport_failed',
        ]);

        $transport = new RecordingPostbackTransport;
        $duringSend = null;
        $transport->onSend = function () use (&$duringSend, $delivery): void {
            $fresh = $delivery->fresh();
            $duringSend = [$fresh->status, $fresh->attempts];
        };
        app()->instance(CreatorPostbackTransport::class, $transport);

        $result = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

        expect($duringSend)->toBe([PostbackDeliveryStatus::Pending, 2])
            ->and($result->status)->toBe(PostbackDeliveryStatus::Delivered)
            ->and($transport->sent)->toHaveCount(1);

        $crashed = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Pending,
            'attempts' => 1,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->subMinutes(10),
        ]);
        $crashed->forceFill([
            'created_at' => CarbonImmutable::now()->subHour(),
            'updated_at' => CarbonImmutable::now()->subHour(),
        ])->save();

        Queue::fake();
        app(LockMaturedLegs::class)->execute();
        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);

        $recoveryTransport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $recoveryTransport);
        (new DeliverCreatorPostbackJob((string) $crashed->getKey()))->handle(app(DeliverCreatorPostback::class));

        expect($crashed->fresh()->status)->toBe(PostbackDeliveryStatus::Delivered)
            ->and($crashed->fresh()->attempts)->toBe(2)
            ->and($recoveryTransport->sent)->toHaveCount(1);
    });

    test('a final expired claim terminalizes explicitly without sending', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Failed,
            'attempts' => 3,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->subMinutes(10),
            'last_error' => null,
        ]);

        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $result = app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey());

        expect($result->status)->toBe(PostbackDeliveryStatus::Failed)
            ->and($result->last_error)->toBe('max_attempts_exhausted')
            ->and($result->attempt_token)->toBeNull()
            ->and($result->lease_expires_at)->toBeNull()
            ->and($transport->sent)->toBe([]);
    });

    test('an unsuccessful outcome without a transport error stores a canonical retryable reason and is swept', function (): void {
        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Pending,
            'attempts' => 0,
        ]);

        $transport = new RecordingPostbackTransport(new CreatorPostbackResponse(false, 503));
        app()->instance(CreatorPostbackTransport::class, $transport);

        expect(fn () => app(DeliverCreatorPostback::class)->execute((string) $delivery->getKey()))
            ->toThrow(RuntimeException::class, 'retry scheduled')
            ->and($delivery->fresh()->status)->toBe(PostbackDeliveryStatus::Failed)
            ->and($delivery->fresh()->last_error)->toBe('delivery_failed')
            ->and($delivery->fresh()->attempts)->toBe(1)
            ->and($delivery->fresh()->lease_expires_at)->toBeNull();

        $delivery->forceFill(['updated_at' => CarbonImmutable::now()->subHour()])->save();

        Queue::fake();
        app(LockMaturedLegs::class)->execute();

        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);
        Queue::assertPushed(DeliverCreatorPostbackJob::class, fn (DeliverCreatorPostbackJob $pushed): bool => $pushed->deliveryId === (string) $delivery->getKey());
    });

    test('the delivery job does not redispatch itself on the sync queue driver', function (): void {
        Queue::fake();

        $endpoint = CreatorPostbackEndpoint::factory()->create(['is_active' => true]);
        $delivery = CreatorPostbackDelivery::factory()->forEndpoint($endpoint)->create([
            'status' => PostbackDeliveryStatus::Pending,
            'attempt_token' => (string) Str::uuid(),
            'lease_expires_at' => now()->addMinutes(5),
            'attempts' => 1,
        ]);

        $transport = new RecordingPostbackTransport;
        app()->instance(CreatorPostbackTransport::class, $transport);

        $job = new DeliverCreatorPostbackJob((string) $delivery->getKey());
        $job->setJob(Mockery::mock(SyncJob::class));
        $job->handle(app(DeliverCreatorPostback::class));

        expect($transport->sent)->toBe([])
            ->and($delivery->fresh()->status)->toBe(PostbackDeliveryStatus::Pending)
            ->and($delivery->fresh()->attempts)->toBe(1);

        Queue::assertNothingPushed();
    });

    test('a ConversionLocked listener failure rolls the maturity lock back for scheduler retry', function (): void {
        Queue::fake();

        $affiliate = postbackAffiliate();
        $site = AffiliateSite::factory()->verified()->create(['domain' => 'pb-lock-' . uniqid() . '.example']);
        $offer = AffiliateOffer::factory()->published()->forSite($site)->create([
            'rate_base_bp' => 1000,
            'network_fee_bp' => null,
            'currency' => 'MYR',
            'requires_approval' => false,
            'locking_days' => 7,
        ]);

        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionLocked->value],
        ]);

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'LOCK-POSTBACK-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'LOCK-POSTBACK-1', 1000, 'MYR'),
        );

        expect($leg->status)->toBe(LegStatus::Pending);

        $failListener = true;
        Event::listen(ConversionLocked::class, function () use (&$failListener): void {
            if ($failListener) {
                throw new RuntimeException('Postback enqueue interrupted.');
            }
        });

        $asOf = CarbonImmutable::now()->addDays(8);

        expect(fn () => CarbonImmutable::withTestNow($asOf, fn (): array => app(LockMaturedLegs::class)->execute($asOf)))
            ->toThrow(RuntimeException::class, 'Maturity locking failed for 1 leg(s)')
            ->and($leg->fresh()->status)->toBe(LegStatus::Pending)
            ->and(CreatorPostbackDelivery::query()->count())->toBe(0);

        $failListener = false;

        Queue::fake();

        $locked = CarbonImmutable::withTestNow($asOf, fn (): array => app(LockMaturedLegs::class)->execute($asOf));

        expect($locked)->toContain((string) $leg->getKey())
            ->and($leg->fresh()->status)->toBe(LegStatus::Posted)
            ->and(CreatorPostbackDelivery::query()->sole()->status)->toBe(PostbackDeliveryStatus::Pending)
            ->and(CreatorPostbackDelivery::query()->sole()->event_type)->toBe(PostbackEventType::ConversionLocked->value);

        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);
    });

    test('a duplicate reversal redrives the reversed postback enqueue after a lost event', function (): void {
        Queue::fake();

        $affiliate = postbackAffiliate();
        $offer = postbackOffer();

        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionReversed->value],
        ]);

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'DUP-REVERSE-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'DUP-REVERSE-1', 1000, 'MYR'),
        );

        Event::fake([ConversionReversed::class]);

        $first = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund');

        expect(CreatorPostbackDelivery::query()->count())->toBe(0);

        $second = app(ReverseConversionLeg::class)->execute((string) $leg->getKey(), 'refund');

        expect((string) $second->getKey())->toBe((string) $first->getKey())
            ->and(CreatorPostbackDelivery::query()->sole()->event_type)->toBe(PostbackEventType::ConversionReversed->value)
            ->and(CreatorPostbackDelivery::query()->sole()->status)->toBe(PostbackDeliveryStatus::Pending);

        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);
    });

    test('a duplicate adjustment redrives the adjusted postback enqueue after a lost event', function (): void {
        Queue::fake();

        $affiliate = postbackAffiliate();
        $offer = postbackOffer();

        app(ConfigureCreatorPostback::class)->execute((string) $affiliate->getKey(), [
            'url_template' => 'https://creator.example/pb?leg={leg_id}',
            'http_method' => 'GET',
            'events' => [PostbackEventType::ConversionAdjusted->value],
        ]);

        $leg = app(PostConversionLeg::class)->execute(
            offerId: (string) $offer->getKey(),
            affiliateId: (string) $affiliate->getKey(),
            revenueMinor: 10000,
            currency: 'MYR',
            externalReference: 'DUP-ADJUST-1',
            externalCommission: externalNetworkCommission((string) $offer->getKey(), 'DUP-ADJUST-1', 1000, 'MYR'),
        );

        Event::fake([ConversionAdjusted::class]);

        $first = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'ADJ-DUP-1', 5000, 'price correction', newCommissionMinor: 1500, commissionEvidenceReference: 'EVID-ADJ-DUP-1');

        expect(CreatorPostbackDelivery::query()->count())->toBe(0);

        $second = app(AdjustConversionLeg::class)->execute((string) $leg->getKey(), 'ADJ-DUP-1', 5000, 'price correction', newCommissionMinor: 1500, commissionEvidenceReference: 'EVID-ADJ-DUP-1');

        expect((string) $second->getKey())->toBe((string) $first->getKey())
            ->and(CreatorPostbackDelivery::query()->sole()->event_type)->toBe(PostbackEventType::ConversionAdjusted->value)
            ->and(CreatorPostbackDelivery::query()->sole()->status)->toBe(PostbackDeliveryStatus::Pending);

        Queue::assertPushedTimes(DeliverCreatorPostbackJob::class, 1);
    });
});
