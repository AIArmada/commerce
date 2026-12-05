<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\CanonicalJson;
use Illuminate\Support\Facades\DB;

it('normalizes JSONB object key order recursively without changing list order or scalar types', function (): void {
    $payload = ['long_key' => ['long_nested' => true, 'z' => '1'], 'z' => [1, 2]];
    $stored = json_decode((string) DB::scalar('SELECT CAST(? AS jsonb)::text', [json_encode($payload, JSON_THROW_ON_ERROR)]), true, 512, JSON_THROW_ON_ERROR);

    expect($stored)->not->toBe($payload)
        ->and(CanonicalJson::normalize($stored))->toBe(CanonicalJson::normalize($payload))
        ->and(CanonicalJson::normalize(['z' => [2, 1]]))->not->toBe(CanonicalJson::normalize(['z' => [1, 2]]))
        ->and(CanonicalJson::normalize(['z' => '1']))->not->toBe(CanonicalJson::normalize(['z' => 1]));
});
