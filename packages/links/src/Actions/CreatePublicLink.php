<?php

declare(strict_types=1);

namespace AIArmada\Links\Actions;

use AIArmada\CommerceSupport\Support\PublicHandle;
use AIArmada\Links\Contracts\SlugGeneratorInterface;
use AIArmada\Links\Models\Link;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;

final readonly class CreatePublicLink
{
    use AsAction;

    public function __construct(private readonly SlugGeneratorInterface $slugs) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>|null  $allowedHosts
     * @param  list<string>  $slugParameters
     */
    public function handle(array $attributes, string $style = 'short', ?string $handle = null, ?string $label = null, ?bool $requireHttps = null, ?array $allowedHosts = null, array $slugParameters = []): Link
    {
        Validator::make(['link_style' => $style], ['link_style' => ['required', 'in:short,branded']])->validate();
        Validator::make($attributes, ['name' => ['required', 'string', 'max:255']])->validate();
        $prefix = null;
        $base = '';

        if ($style === 'branded') {
            $prefix = $handle === null ? null : PublicHandle::normalize($handle);
            Validator::make(['handle' => $prefix], ['handle' => PublicHandle::rules()])->validate();
            $base = mb_rtrim(mb_substr(Str::slug($label ?? $attributes['name'] ?? 'link'), 0, 60), '-');
            $base = $base !== '' ? $base . '-' : 'link-';
        }

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $slug = $base . $this->slugs->generate(10);
            $createAttributes = array_merge($attributes, [
                'slug' => $slug,
                'slug_prefix' => $prefix,
                'require_signature' => false,
            ]);

            if ($slugParameters !== []) {
                $parameters = is_array($attributes['parameters'] ?? null) ? $attributes['parameters'] : [];

                foreach ($slugParameters as $key) {
                    if (is_string($key) && $key !== '') {
                        $parameters[$key] = $slug;
                    }
                }

                $createAttributes['parameters'] = $parameters;
            }

            try {
                return (new Link)->getConnection()->transaction(fn (): Link => CreateLink::run(
                    $createAttributes,
                    $requireHttps,
                    $allowedHosts,
                ));
            } catch (ValidationException $exception) {
                if (! isset($exception->errors()['slug'])) {
                    throw $exception;
                }
            } catch (UniqueConstraintViolationException $exception) {
                if (! Link::query()->withoutOwnerScope()->where('slug', $slug)->exists()) {
                    throw $exception;
                }
            }
        }

        throw new RuntimeException('Unable to mint a unique public link slug.');
    }
}
