<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Aggregate\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Communications\Models\Communication;
use Eloquent;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $communication_id
 * @property string|null $content_id
 * @property string|null $attachable_type
 * @property string|null $attachable_id
 * @property string|null $storage_disk
 * @property string|null $storage_path
 * @property string $filename
 * @property string|null $mime_type
 * @property int|null $size_bytes
 * @property string|null $checksum
 * @property string|null $inline_content_id
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Communication $communication
 * @property-read CommunicationContent|null $content
 * @property-read Model|Eloquent $attachable
 * @property-read Model|Eloquent $owner
 */
final class CommunicationAttachment extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $fillable = [
        'communication_id',
        'content_id',
        'attachable_id',
        'storage_disk',
        'storage_path',
        'filename',
        'mime_type',
        'size_bytes',
        'checksum',
        'inline_content_id',
        'metadata',
    ];

    protected static string $ownerScopeConfigKey = 'communications.owner';

    public function getTable(): string
    {
        return config('communications.database.tables.attachments', 'communication_attachments');
    }

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Communication, $this>
     */
    public function communication(): BelongsTo
    {
        return $this->belongsTo(Communication::class, 'communication_id');
    }

    /**
     * @return BelongsTo<CommunicationContent, $this>
     */
    public function content(): BelongsTo
    {
        return $this->belongsTo(CommunicationContent::class, 'content_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    protected static function booted(): void
    {
        static::saving(function (CommunicationAttachment $attachment): void {
            self::validateStorage($attachment);
        });
    }

    private static function validateStorage(CommunicationAttachment $attachment): void
    {
        $filename = $attachment->getAttribute('filename');
        $disk = $attachment->getAttribute('storage_disk');
        $path = $attachment->getAttribute('storage_path');
        $mime = $attachment->getAttribute('mime_type');
        $size = $attachment->getAttribute('size_bytes');

        if (! is_string($filename) || mb_trim($filename) === '') {
            throw new InvalidArgumentException('Attachment filename must not be empty.');
        }

        if ($disk !== null) {
            if (! is_string($disk) || mb_trim($disk) === '') {
                throw new InvalidArgumentException('Attachment storage disk must not be empty.');
            }

            $allowedDisks = config('communications.attachments.allowed_disks');

            if (is_array($allowedDisks) && $allowedDisks !== [] && ! in_array($disk, $allowedDisks, true)) {
                throw new InvalidArgumentException(
                    "Attachment storage disk [{$disk}] is not allowed.",
                );
            }
        }

        if ($path !== null) {
            if (! is_string($path) || mb_trim($path) === '') {
                throw new InvalidArgumentException('Attachment storage path must not be empty.');
            }

            if (
                str_contains($path, '..')
                || str_starts_with($path, '/')
                || str_starts_with($path, '\\')
                || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
                || (bool) preg_match('/^[A-Za-z]:[\\\\\/]/', $path)
                || str_contains($path, '://')
            ) {
                throw new InvalidArgumentException('Attachment storage path must be a relative path without traversal.');
            }
        }

        if ($mime !== null) {
            if (! is_string($mime) || preg_match('/^[\w.+-]+\/[\w.+-]+$/', $mime) !== 1) {
                throw new InvalidArgumentException('Attachment mime type must be a valid type/subtype value.');
            }

            $allowedMimes = config('communications.attachments.allowed_mimes');

            if (
                is_array($allowedMimes) && $allowedMimes !== []
                && ! in_array(mb_strtolower($mime), array_map(static fn (mixed $mime): string => mb_strtolower((string) $mime), $allowedMimes), true)
            ) {
                throw new InvalidArgumentException(
                    "Attachment mime type [{$mime}] is not allowed.",
                );
            }
        }

        if ($size !== null) {
            $maxSize = max(0, (int) config('communications.attachments.max_size_bytes', 10485760));

            if ($size < 0 || $size > $maxSize) {
                throw new InvalidArgumentException(
                    "Attachment size must be between 0 and {$maxSize} bytes.",
                );
            }
        }
    }
}
