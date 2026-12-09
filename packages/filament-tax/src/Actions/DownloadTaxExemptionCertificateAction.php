<?php

declare(strict_types=1);

namespace AIArmada\FilamentTax\Actions;

use AIArmada\CommerceSupport\Support\Filament\OwnerUiScope;
use AIArmada\Tax\Models\TaxExemption;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class DownloadTaxExemptionCertificateAction
{
    public function execute(TaxExemption $exemption): StreamedResponse
    {
        try {
            $visible = OwnerUiScope::apply(TaxExemption::query(), includeGlobal: false)
                ->whereKey($exemption->getKey())
                ->first();
        } catch (AuthorizationException) {
            $visible = null;
        }

        if (! $visible instanceof TaxExemption) {
            throw new NotFoundHttpException('Certificate document not found.');
        }

        $path = $visible->document_path;

        if (! $path) {
            throw new NotFoundHttpException('No certificate document found.');
        }

        $path = Str::ltrim($path, '/');

        $allowedPrefix = mb_rtrim((string) config('filament-tax.certificates.directory', 'tax-exemptions'), '/') . '/';

        if (
            (! Str::startsWith($path, $allowedPrefix))
            || Str::contains($path, ['..', '\\'])
            || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
        ) {
            throw new NotFoundHttpException('Invalid certificate path.');
        }

        $disk = Storage::disk((string) config('filament-tax.certificates.disk', 'local'));

        if (! $disk->exists($path)) {
            throw new NotFoundHttpException('Certificate document not found.');
        }

        /** @var StreamedResponse $response */
        $response = $disk->download($path, basename($path));

        return $response;
    }
}
