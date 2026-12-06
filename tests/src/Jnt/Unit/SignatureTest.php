<?php

declare(strict_types=1);

use AIArmada\Jnt\Drivers\JntClient;

it('generates the known digest for a synthetic signing vector', function (): void {
    $client = new JntClient(
        baseUrl: 'https://example.test',
        apiAccount: 'test-account',
        privateKey: 'synthetic-test-key',
        config: []
    );

    $bizContent = '{"customerCode":"TEST-CUSTOMER","txlogisticId":"TEST123"}';
    $method = new ReflectionMethod($client, 'generateDigest');

    expect($method->invoke($client, $bizContent))->toBe('lURNNjtd9eYLg8GmKaGvhQ==');
});
