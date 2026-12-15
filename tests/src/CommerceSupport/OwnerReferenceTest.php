<?php

declare(strict_types=1);

use AIArmada\Commerce\Tests\Fixtures\Models\User;
use AIArmada\CommerceSupport\Contracts\OwnerScopeIdentifiable;
use AIArmada\CommerceSupport\Persistence\OwnerCache;
use AIArmada\CommerceSupport\Persistence\OwnerFilesystem;
use AIArmada\CommerceSupport\Support\OwnerReference;
use AIArmada\CommerceSupport\Support\OwnerScopeKey;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\CommerceSupport\Support\OwnerTuple\ParsedOwnerTuple;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Cache::flush();
    Storage::fake('local');

    Schema::dropIfExists('owner_reference_integer_owners');
    Schema::create('owner_reference_integer_owners', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
});

describe('OwnerReference', function (): void {
    it('constructs references from string and integer ids', function (): void {
        $stringReference = new OwnerReference('App\\Models\\Store', 'store-uuid');
        $integerReference = new OwnerReference('App\\Models\\Team', 42);

        expect($stringReference)->toBeInstanceOf(OwnerScopeIdentifiable::class)
            ->and($stringReference->getMorphClass())->toBe('App\\Models\\Store')
            ->and($stringReference->getKey())->toBe('store-uuid')
            ->and($integerReference->getMorphClass())->toBe('App\\Models\\Team')
            ->and($integerReference->getKey())->toBe(42);
    });

    it('rejects empty owner types and empty string ids', function (): void {
        expect(fn () => new OwnerReference('', 'store-1'))
            ->toThrow(InvalidArgumentException::class);

        expect(fn () => new OwnerReference('store', ''))
            ->toThrow(InvalidArgumentException::class);
    });

    it('builds references from valid type and id tuples', function (): void {
        $stringReference = OwnerReference::fromTypeAndId('App\\Models\\Store', 'store-uuid');
        $integerReference = OwnerReference::fromTypeAndId('App\\Models\\Team', 7);

        expect($stringReference)->toBeInstanceOf(OwnerReference::class)
            ->and($stringReference?->getMorphClass())->toBe('App\\Models\\Store')
            ->and($stringReference?->getKey())->toBe('store-uuid')
            ->and($integerReference?->getMorphClass())->toBe('App\\Models\\Team')
            ->and($integerReference?->getKey())->toBe(7);
    });

    it('returns null for explicit global tuples', function (): void {
        expect(OwnerReference::fromTypeAndId(null, null))->toBeNull();
    });

    it('rejects malformed tuples', function (?string $ownerType, string | int | null $ownerId): void {
        expect(fn () => OwnerReference::fromTypeAndId($ownerType, $ownerId))
            ->toThrow(
                InvalidArgumentException::class,
                'Owner type and owner id must both be present and non-empty, or both be null.',
            );
    })->with([
        'missing id' => ['App\\Models\\Store', null],
        'missing type' => [null, 'store-1'],
        'empty type' => ['', 'store-1'],
        'empty type with missing id' => ['', null],
        'empty string id' => ['App\\Models\\Store', ''],
        'missing type with empty id' => [null, ''],
        'empty type and empty id' => ['', ''],
    ]);

    it('accepts integer zero and string zero owner ids with hash parity', function (): void {
        $integerReference = new OwnerReference('App\\Models\\Team', 0);
        $stringReference = new OwnerReference('App\\Models\\Store', '0');
        $integerFromTuple = OwnerReference::fromTypeAndId('App\\Models\\Team', 0);
        $stringFromTuple = OwnerReference::fromTypeAndId('App\\Models\\Store', '0');

        $integerModel = new OwnerReferenceKeyStub;
        $integerModel->morphClassValue = 'App\\Models\\Team';
        $integerModel->ownerKey = 0;

        $stringModel = new OwnerReferenceKeyStub;
        $stringModel->morphClassValue = 'App\\Models\\Store';
        $stringModel->ownerKey = '0';

        $integerFromModel = OwnerReference::fromModel($integerModel);
        $stringFromModel = OwnerReference::fromModel($stringModel);

        expect($integerReference->getKey())->toBe(0)
            ->and($stringReference->getKey())->toBe('0')
            ->and($integerFromTuple?->getKey())->toBe(0)
            ->and($stringFromTuple?->getKey())->toBe('0')
            ->and($integerFromModel->getKey())->toBe(0)
            ->and($stringFromModel->getKey())->toBe('0')
            ->and(OwnerScopeKey::forOwner($integerReference))->toBe(OwnerScopeKey::forOwner($integerFromModel))
            ->and(OwnerScopeKey::forOwner($stringReference))->toBe(OwnerScopeKey::forOwner($stringFromModel))
            ->and(OwnerScopeKey::forOwner($integerFromModel))->toBe(OwnerScopeKey::forOwner($integerModel))
            ->and(OwnerScopeKey::forOwner($stringFromModel))->toBe(OwnerScopeKey::forOwner($stringModel));
    });

    it('builds references from live models with parity to OwnerScopeKey', function (): void {
        $uuidOwner = User::query()->create([
            'name' => 'Reference Owner',
            'email' => 'owner-reference-uuid@example.com',
            'password' => 'secret',
        ]);

        $integerOwner = OwnerReferenceIntegerOwner::query()->create([
            'name' => 'Integer Owner',
        ]);

        $uuidReference = OwnerReference::fromModel($uuidOwner);
        $integerReference = OwnerReference::fromModel($integerOwner);

        expect($uuidReference->getMorphClass())->toBe($uuidOwner->getMorphClass())
            ->and($uuidReference->getKey())->toBe($uuidOwner->getKey())
            ->and(OwnerScopeKey::forOwner($uuidReference))->toBe(OwnerScopeKey::forOwner($uuidOwner))
            ->and($integerReference->getMorphClass())->toBe($integerOwner->getMorphClass())
            ->and($integerReference->getKey())->toBe($integerOwner->getKey())
            ->and(OwnerScopeKey::forOwner($integerReference))->toBe(OwnerScopeKey::forOwner($integerOwner));
    });

    it('rejects models with missing or empty keys', function (mixed $key): void {
        $model = new OwnerReferenceKeyStub;
        $model->ownerKey = $key;

        expect(fn () => OwnerReference::fromModel($model))
            ->toThrow(InvalidArgumentException::class);
    })->with([
        'null key' => [null],
        'empty string key' => [''],
        'array key' => [['id']],
    ]);

    it('converts owner tuples to scope identifiable references', function (): void {
        $parsed = OwnerTupleParser::fromRow(
            row: [
                'owner_type' => 'App\\Models\\Store',
                'owner_id' => 'store-1',
            ],
            columns: new OwnerTupleColumns,
        );

        $reference = $parsed->toScopeIdentifiable();

        expect($reference)->toBeInstanceOf(OwnerReference::class)
            ->and($reference)->toBeInstanceOf(OwnerScopeIdentifiable::class)
            ->and($reference?->getMorphClass())->toBe('App\\Models\\Store')
            ->and($reference?->getKey())->toBe('store-1');
    });

    it('returns null when converting explicit global tuples', function (): void {
        expect(ParsedOwnerTuple::explicitGlobal()->toScopeIdentifiable())->toBeNull();
    });

    it('throws when converting unresolved tuples', function (ParsedOwnerTuple $tuple): void {
        expect(fn () => $tuple->toScopeIdentifiable())
            ->toThrow(
                RuntimeException::class,
                'Owner tuple is unresolved and cannot be converted to an owner scope reference.',
            );
    })->with([
        'empty unresolved' => [ParsedOwnerTuple::unresolved()],
        'partial unresolved' => [ParsedOwnerTuple::unresolved('App\\Models\\Store', 'store-1')],
    ]);

    it('keeps OwnerFilesystem access working after the owner model row is deleted', function (): void {
        $owner = OwnerReferenceIntegerOwner::query()->create([
            'name' => 'Deleted Owner',
        ]);

        $ownerType = $owner->getMorphClass();
        $ownerId = $owner->getKey();
        $relativePath = 'invoices/2025-01.pdf';

        expect(OwnerFilesystem::put($owner, $relativePath, 'invoice-content'))->toBeTrue();

        $modelPath = OwnerFilesystem::path($owner, $relativePath);
        $owner->delete();

        expect(OwnerReferenceIntegerOwner::query()->find($ownerId))->toBeNull();

        $reference = OwnerReference::fromTypeAndId($ownerType, $ownerId);

        expect($reference)->toBeInstanceOf(OwnerReference::class)
            ->and(OwnerFilesystem::path($reference, $relativePath))->toBe($modelPath)
            ->and(OwnerFilesystem::exists($reference, $relativePath))->toBeTrue()
            ->and(OwnerFilesystem::delete($reference, $relativePath))->toBeTrue()
            ->and(OwnerFilesystem::exists($reference, $relativePath))->toBeFalse();
    });

    it('keeps OwnerCache keys identical between a live model and its reference', function (): void {
        $owner = User::query()->create([
            'name' => 'Cache Owner',
            'email' => 'owner-reference-cache@example.com',
            'password' => 'secret',
        ]);

        $reference = OwnerReference::fromTypeAndId($owner->getMorphClass(), $owner->getKey());

        expect(OwnerCache::key($reference, 'cart.summary'))->toBe(OwnerCache::key($owner, 'cart.summary'));

        OwnerCache::put($owner, 'cart.summary', 'cached-value');

        expect(OwnerCache::get($reference, 'cart.summary'))->toBe('cached-value');
    });
});

final class OwnerReferenceIntegerOwner extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    public function getTable(): string
    {
        return 'owner_reference_integer_owners';
    }
}

final class OwnerReferenceKeyStub extends Model
{
    public mixed $ownerKey = null;

    public string $morphClassValue = 'owner-reference-stub';

    public function getKey(): mixed
    {
        return $this->ownerKey;
    }

    public function getMorphClass(): string
    {
        return $this->morphClassValue;
    }
}
