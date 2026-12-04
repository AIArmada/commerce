<?php

declare(strict_types=1);

use AIArmada\Shipping\Data\LabelData;

describe('LabelData', function (): void {
    it('can create label data with required fields', function (): void {
        $label = new LabelData(
            format: 'pdf',
            url: 'https://example.com/label.pdf',
            content: base64_encode('fake pdf content'),
            size: 'a4',
            trackingNumber: 'TRACK123'
        );

        expect($label->format)->toBe('pdf');
        expect($label->url)->toBe('https://example.com/label.pdf');
        expect($label->content)->toBe(base64_encode('fake pdf content'));
        expect($label->size)->toBe('a4');
        expect($label->trackingNumber)->toBe('TRACK123');
        expect($label->hasUrl())->toBeTrue();
        expect($label->hasContent())->toBeTrue();
    });

    it('can create label data with minimal fields', function (): void {
        $label = new LabelData(format: 'zpl');

        expect($label->format)->toBe('zpl');
        expect($label->url)->toBeNull();
        expect($label->content)->toBeNull();
        expect($label->size)->toBeNull();
        expect($label->trackingNumber)->toBeNull();
        expect($label->hasUrl())->toBeFalse();
        expect($label->hasContent())->toBeFalse();
        expect($label->getDecodedContent())->toBeNull();

        $urlOnly = new LabelData(format: 'pdf', url: 'https://example.com/label.pdf');

        expect($urlOnly->hasUrl())->toBeTrue()
            ->and($urlOnly->hasContent())->toBeFalse()
            ->and($urlOnly->getDecodedContent())->toBeNull();
    });

    it('decodes base64 content', function (): void {
        $originalContent = 'This is the decoded content';
        $encodedContent = base64_encode($originalContent);

        $label = new LabelData(format: 'zpl', content: $encodedContent);

        expect($label->getDecodedContent())->toBe($originalContent)
            ->and($label->hasUrl())->toBeFalse()
            ->and($label->hasContent())->toBeTrue();
    });
});
