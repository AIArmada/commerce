<?php

declare(strict_types=1);

namespace AIArmada\Affiliates\Features\Attribution\Support;

final class PublicReferralPath
{
    private const DEFAULT_TEMPLATE = 'r/{affiliateCode}';

    private const PLACEHOLDER = '{affiliateCode}';

    private const CODE_PATTERN = '[a-zA-Z0-9_\-]+';

    public static function entryUrl(string $affiliateCode): string
    {
        return url('/' . str_replace(self::PLACEHOLDER, rawurlencode($affiliateCode), self::template()));
    }

    /**
     * @return array{code: string, redirectPath: string}|null
     */
    public static function match(string $requestPath): ?array
    {
        $template = self::template();
        [$before, $after] = explode(self::PLACEHOLDER, $template, 2);
        $pattern = '#/' . preg_quote($before, '#') . '(' . self::CODE_PATTERN . ')' . preg_quote($after, '#') . '$#';

        if (preg_match($pattern, $requestPath, $matches) !== 1) {
            return null;
        }

        $prefix = mb_substr($requestPath, 0, mb_strlen($requestPath) - mb_strlen($matches[0]));

        return [
            'code' => $matches[1],
            'redirectPath' => $prefix === '' ? '/' : $prefix,
        ];
    }

    private static function template(): string
    {
        $configured = config('affiliates.public_pages.route.path', self::DEFAULT_TEMPLATE);
        $template = is_string($configured) ? mb_trim($configured, '/') : '';

        if ($template === '' || ! str_contains($template, self::PLACEHOLDER)) {
            return self::DEFAULT_TEMPLATE;
        }

        return $template;
    }
}
