<?php

declare(strict_types=1);

namespace AIArmada\Persons\Features\Credentials\Models;

use AIArmada\Persons\Database\Factories\CredentialDefinitionFactory;
use AIArmada\Persons\Enums\CredentialType;
use AIArmada\Persons\Features\Credentials\Actions\DeleteCredentialDefinition;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * @property string $id
 * @property string $name
 * @property string|null $short_form
 * @property string|null $field
 * @property CredentialType $credential_type
 * @property string|null $language_code
 * @property-read Collection<int, CredentialAssignment> $assignments
 */
final class CredentialDefinition extends Model
{
    use HasFactory;
    use HasUuids;

    protected $table = 'credential_definitions';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'short_form',
        'field',
        'credential_type',
        'language_code',
    ];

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
        static::deleting(function (CredentialDefinition $definition): void {
            app(DeleteCredentialDefinition::class)->deleteAssignments($definition);
        });
    }

    protected static function newFactory(): CredentialDefinitionFactory
    {
        return CredentialDefinitionFactory::new();
    }

    protected function casts(): array
    {
        return [
            'credential_type' => CredentialType::class,
        ];
    }

    /**
     * @return HasMany<CredentialAssignment, $this>
     */
    public function assignments(): HasMany
    {
        return $this->hasMany(CredentialAssignment::class, 'credential_id');
    }
}
