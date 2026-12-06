<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Contracts\OwnerScopeIdentifiable;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use Illuminate\Support\Facades\Storage;

function filesystemTestOwner(string $key): OwnerScopeIdentifiable
{
    return new class($key) implements OwnerScopeIdentifiable
    {
        public function __construct(private string $key) {}

        public function getMorphClass(): string
        {
            return 'store';
        }

        public function getKey(): mixed
        {
            return $this->key;
        }
    };
}

describe('OwnerFilesystem', function (): void {
    beforeEach(function (): void {
        Storage::fake('local');
    });

    it('builds owner-scoped filesystem paths', function (): void {
        $owner = filesystemTestOwner('store-123');

        $path = OwnerFilesystem::path($owner, 'invoices/2025-01.pdf');

        expect($path)->toMatch('/^owners\/[a-f0-9]{64}\/invoices\/2025-01\.pdf$/');
    });

    it('builds global filesystem paths for null owner', function (): void {
        $path = OwnerFilesystem::path(null, 'backups/data.sql');

        expect($path)->toBe('owners/' . OwnerScopeKey::GLOBAL . '/backups/data.sql');
    });

    it('rejects empty relative paths', function (): void {
        expect(fn () => OwnerFilesystem::path(null, ''))
            ->toThrow(InvalidArgumentException::class, 'cannot be empty');
    });

    it('rejects paths with directory traversal', function (): void {
        expect(fn () => OwnerFilesystem::path(null, '../../../etc/passwd'))
            ->toThrow(InvalidArgumentException::class, 'invalid traversal');

        expect(fn () => OwnerFilesystem::path(null, '/etc/passwd'))
            ->toThrow(InvalidArgumentException::class, 'invalid traversal');
    });

    it('rejects traversal evasions', function (string $evil): void {
        expect(fn () => OwnerFilesystem::path(null, $evil))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        'encoded dots' => '..%2f..%2fetc%2fpasswd',
        'double-encoded dots' => '..%252f..%252fetc%252fpasswd',
        'encoded separators' => 'invoices%2f..%2f..%2fetc%2fpasswd',
        'backslash traversal' => '..\\..\\secret.txt',
        'mixed separators' => 'invoices\\..\\..\\secret.txt',
        'windows drive path' => 'C:\\Windows\\secret.txt',
        'windows drive relative' => 'C:secret.txt',
        'dot segment' => 'invoices/./secret.txt',
        'empty segment' => 'invoices//secret.txt',
        'trailing slash' => 'invoices/',
        'null byte' => "invoices\x00.txt",
    ]);

    it('stores, retrieves, checks and deletes files for an owner', function (): void {
        $owner = filesystemTestOwner('store-lifecycle');

        expect(OwnerFilesystem::put($owner, 'test.txt', 'Hello, Owner!'))->toBeTrue()
            ->and(Storage::disk()->get(OwnerFilesystem::path($owner, 'test.txt')))->toBe('Hello, Owner!')
            ->and(OwnerFilesystem::get($owner, 'test.txt'))->toBe('Hello, Owner!')
            ->and(OwnerFilesystem::exists($owner, 'test.txt'))->toBeTrue()
            ->and(OwnerFilesystem::exists($owner, 'missing.txt'))->toBeFalse()
            ->and(OwnerFilesystem::get($owner, 'missing.txt', 'default-content'))->toBe('default-content');

        expect(OwnerFilesystem::delete($owner, 'test.txt'))->toBeTrue()
            ->and(OwnerFilesystem::exists($owner, 'test.txt'))->toBeFalse();
    });

    it('prevents file access across different owners', function (): void {
        $owner1 = filesystemTestOwner('store-1');

        $owner2 = filesystemTestOwner('store-2');

        OwnerFilesystem::put($owner1, 'secret.txt', 'owner1-data');

        expect(OwnerFilesystem::get($owner2, 'secret.txt'))->toBeNull();
    });

    it('copies files within owner scope', function (): void {
        $owner = filesystemTestOwner('store-copy');

        OwnerFilesystem::put($owner, 'original.txt', 'original content');
        $result = OwnerFilesystem::copy($owner, 'original.txt', 'copied.txt');

        expect($result)->toBeTrue()
            ->and(OwnerFilesystem::get($owner, 'copied.txt'))->toBe('original content');
    });

    it('moves files within owner scope', function (): void {
        $owner = filesystemTestOwner('store-move');

        OwnerFilesystem::put($owner, 'source.txt', 'source content');
        $result = OwnerFilesystem::move($owner, 'source.txt', 'dest.txt');

        expect($result)->toBeTrue()
            ->and(OwnerFilesystem::exists($owner, 'source.txt'))->toBeFalse()
            ->and(OwnerFilesystem::get($owner, 'dest.txt'))->toBe('source content');
    });

    it('isolates global and owner files', function (): void {
        $owner = filesystemTestOwner('store-iso');

        OwnerFilesystem::put(null, 'shared.txt', 'global');
        OwnerFilesystem::put($owner, 'shared.txt', 'owner');

        expect(OwnerFilesystem::get(null, 'shared.txt'))->toBe('global')
            ->and(OwnerFilesystem::get($owner, 'shared.txt'))->toBe('owner');
    });
});
