<?php

declare(strict_types=1);

namespace AIArmada\Docs\Features\Payments\Models;

use AIArmada\CommerceSupport\Concerns\HasCommerceAudit;
use AIArmada\CommerceSupport\Concerns\LogsCommerceActivity;
use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Docs\Enums\DocPaymentStatus;
use AIArmada\Docs\Models\Doc;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Tracks payments made against documents.
 *
 * @property string $id
 * @property string $doc_id
 * @property DocPaymentStatus $status
 * @property int $amount_minor
 * @property string $currency
 * @property string $payment_method
 * @property string|null $reference
 * @property string|null $transaction_id
 * @property CarbonImmutable $paid_at
 * @property CarbonImmutable|null $refunded_at
 * @property string|null $notes
 * @property array<string, mixed>|null $metadata
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Doc $doc
 */
final class DocPayment extends Model implements Auditable
{
    use HasCommerceAudit;
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;
    use LogsCommerceActivity;

    protected static string $ownerScopeConfigKey = 'docs.owner';

    protected $fillable = [
        'doc_id',
        'status',
        'amount_minor',
        'currency',
        'payment_method',
        'reference',
        'transaction_id',
        'paid_at',
        'refunded_at',
        'notes',
        'metadata',
    ];

    public function getTable(): string
    {
        return config('docs.database.tables.doc_payments', 'docs_payments');
    }

    protected static function booted(): void
    {
        static::creating(function (DocPayment $payment): void {
            if ($payment->owner_type !== null && $payment->owner_id !== null) {
                return;
            }

            $docId = $payment->getAttribute('doc_id');

            if (! is_string($docId) || $docId === '') {
                return;
            }

            $doc = Doc::query()
                ->withoutOwnerScope()
                ->whereKey($docId)
                ->first();

            if ($doc === null) {
                return;
            }

            if ($doc->owner instanceof Model) {
                $payment->assignOwner($doc->owner);
            }
        });
    }

    /**
     * @return BelongsTo<Doc, $this>
     */
    public function doc(): BelongsTo
    {
        return $this->belongsTo(Doc::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DocPaymentStatus::class,
            'amount_minor' => 'integer',
            'paid_at' => 'immutable_datetime',
            'refunded_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }
}
