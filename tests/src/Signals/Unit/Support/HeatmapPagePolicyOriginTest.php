<?php

declare(strict_types=1);

use AIArmada\Signals\Features\Ingestion\Support\HeatmapPagePolicy;
use Illuminate\Http\Request;

beforeEach(function (): void {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

afterEach(function (): void {
    Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
});

it('requires trusted proxies for tls-terminated reverse proxy requests and still enforces raw host', function (): void {
    $policy = new HeatmapPagePolicy;
    $approvedOrigin = 'https://storefront.example';

    $untrustedRequest = Request::create(
        uri: 'http://storefront.example/api/signals/collect/browser-batch',
        method: 'POST',
        server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_ORIGIN' => $approvedOrigin,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ],
    );

    expect($policy->requestOriginMatchesApprovedOrigin($untrustedRequest, $approvedOrigin))->toBeFalse();

    Request::setTrustedProxies(
        ['127.0.0.1'],
        Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO,
    );

    $trustedWithPreservedHost = Request::create(
        uri: 'http://storefront.example/api/signals/collect/browser-batch',
        method: 'POST',
        server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_ORIGIN' => $approvedOrigin,
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ],
    );

    expect($policy->requestOriginMatchesApprovedOrigin($trustedWithPreservedHost, $approvedOrigin))->toBeTrue();

    $trustedWithRewrittenHost = Request::create(
        uri: 'http://127.0.0.1:8000/api/signals/collect/browser-batch',
        method: 'POST',
        server: [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_ORIGIN' => $approvedOrigin,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'storefront.example',
        ],
    );

    expect($policy->requestOriginMatchesApprovedOrigin($trustedWithRewrittenHost, $approvedOrigin))->toBeFalse();
});
