<?php

declare(strict_types=1);

use AIArmada\Docs\Data\ShareLinkAction;
use AIArmada\FilamentDocs\Resources\DocResource\Pages\ViewDoc;

it('selects the share route according to the allowed actions', function (): void {
    $method = new ReflectionMethod(ViewDoc::class, 'shareLinkRouteName');

    expect($method->invoke(null, [ShareLinkAction::Pdf->value]))->toBe('docs.share.pdf')
        ->and($method->invoke(null, [ShareLinkAction::Pdf->value, ShareLinkAction::View->value]))->toBe('docs.share.show');
});
