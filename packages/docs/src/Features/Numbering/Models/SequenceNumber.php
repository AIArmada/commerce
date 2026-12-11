<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Numbering\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Tracks the last used number for each sequence period.
 *
 * @property string $id
 * @property string $doc_sequence_id
 * @property string $period_key
 * @property int $last_number
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read DocSequence $sequence
 */
final class SequenceNumber extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'docs.owner';

    protected $fillable = [
        'doc_sequence_id',
        'period_key',
        'last_number',
    ];

    public function getTable(): string
    {
        return config('docs.database.tables.sequence_numbers', 'docs_sequence_numbers');
    }

    protected static function booted(): void
    {
        static::creating(function (SequenceNumber $sequenceNumber): void {
            if ($sequenceNumber->owner_type !== null && $sequenceNumber->owner_id !== null) {
                return;
            }

            $sequenceId = $sequenceNumber->getAttribute('doc_sequence_id');

            if (! is_string($sequenceId) || $sequenceId === '') {
                return;
            }

            $sequence = DocSequence::query()
                ->withoutOwnerScope()
                ->whereKey($sequenceId)
                ->first();

            if ($sequence === null) {
                return;
            }

            if ($sequence->owner instanceof Model) {
                $sequenceNumber->assignOwner($sequence->owner);
            }
        });
    }

    /**
     * @return BelongsTo<DocSequence, $this>
     */
    public function sequence(): BelongsTo
    {
        return $this->belongsTo(DocSequence::class, 'doc_sequence_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_number' => 'integer',
        ];
    }
}
