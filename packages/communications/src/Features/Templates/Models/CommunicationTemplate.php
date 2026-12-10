<?php

declare(strict_types=1);

namespace AIArmada\Communications\Features\Templates\Models;

use AIArmada\CommerceSupport\Traits\HasOwner;
use AIArmada\CommerceSupport\Traits\HasOwnerScopeConfig;
use AIArmada\Communications\Enums\TemplateStatus;
use AIArmada\Communications\Features\Templates\Actions\DeleteTemplateVersions;
use Carbon\CarbonImmutable;
use Eloquent;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * @property string $id
 * @property string|null $owner_type
 * @property string|null $owner_id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property string|null $category
 * @property string $default_locale
 * @property TemplateStatus $status
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $disabled_at
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, CommunicationTemplateVersion> $versions
 * @property-read Model|Eloquent $owner
 */
final class CommunicationTemplate extends Model
{
    use HasFactory;
    use HasOwner;
    use HasOwnerScopeConfig;
    use HasUuids;

    protected $table = 'communication_templates';

    protected $fillable = [
        'key',
        'name',
        'description',
        'category',
        'default_locale',
        'published_at',
        'disabled_at',
        'metadata',
    ];

    protected static string $ownerScopeConfigKey = 'communications.owner';

    protected function casts(): array
    {
        return [
            'status' => TemplateStatus::class,
            'published_at' => 'immutable_datetime',
            'disabled_at' => 'immutable_datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * @return HasMany<CommunicationTemplateVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(CommunicationTemplateVersion::class, 'template_id');
    }

    public function delete(): ?bool
    {
        $rejected = new RuntimeException('Model deletion was rejected.');

        try {
            return $this->getConnection()->transaction(function () use ($rejected): ?bool {
                $deleted = parent::delete();

                if ($deleted === false) {
                    throw $rejected;
                }

                return $deleted;
            });
        } catch (RuntimeException $exception) {
            if ($exception === $rejected) {
                return false;
            }

            throw $exception;
        }
    }

    protected static function booted(): void
    {
        static::deleting(function (CommunicationTemplate $template): void {
            app(DeleteTemplateVersions::class)->execute($template);
        });
    }
}
