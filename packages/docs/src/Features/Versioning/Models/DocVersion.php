<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Versioning\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Docs\Database\Factories\DocVersionFactory;
use AIArmada\Docs\Models\Doc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Document version for tracking changes over time.
 *
 * @property string $id
 * @property string $doc_id
 * @property int $version_number
 * @property array<string, mixed> $snapshot
 * @property string|null $change_summary
 * @property string|null $changed_by
 * @property CarbonImmutable $created_at
 * @property-read Doc $doc
 */
final class DocVersion extends Model implements Auditable
{
    use HasCommerceAudit;
    /** @use HasFactory<DocVersionFactory> */
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'docs.owner';

    public $timestamps = false;

    protected $fillable = [
        'doc_id',
        'version_number',
        'snapshot',
        'change_summary',
        'changed_by',
        'created_at',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $version): void {
            if ($version->getAttribute('created_at') === null) {
                $version->created_at = CarbonImmutable::now();
            }
        });
    }

    protected static function newFactory(): DocVersionFactory
    {
        return DocVersionFactory::new();
    }

    public function getTable(): string
    {
        return config('docs.database.tables.doc_versions', 'docs_versions');
    }

    /**
     * @return BelongsTo<Doc, $this>
     */
    public function doc(): BelongsTo
    {
        return $this->belongsTo(Doc::class);
    }

    /**
     * Get the diff between this version and another.
     *
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function diff(?self $other = null): array
    {
        $otherSnapshot = $other->snapshot ?? [];
        $diff = [];

        foreach ($this->snapshot as $key => $value) {
            if (! array_key_exists($key, $otherSnapshot) || $otherSnapshot[$key] !== $value) {
                $diff[$key] = [
                    'old' => $otherSnapshot[$key] ?? null,
                    'new' => $value,
                ];
            }
        }

        return $diff;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'snapshot' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }
}
