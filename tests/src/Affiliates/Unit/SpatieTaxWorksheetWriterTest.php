<?php

declare(strict_types=1);

use AIArmada\Affiliates\Data\TaxRecipientDetails;
use AIArmada\Affiliates\Data\TaxWorksheetRequest;
use AIArmada\Affiliates\Drivers\Tax\SpatieTaxWorksheetWriter;
use AIArmada\Affiliates\Enums\CommissionType;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelPdf\Drivers\BrowsershotDriver;
use Spatie\LaravelPdf\Drivers\PdfDriver;
use Spatie\LaravelPdf\PdfOptions;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/** @param array<string, mixed> $data */
function taxWorksheetRequest(array $data): TaxWorksheetRequest
{
    return new TaxWorksheetRequest(
        (string) $data['affiliate']->getKey(),
        $data['year'],
        $data['total_amount'],
        $data['currency'] ?? 'USD',
        new TaxRecipientDetails($data['tax_info']['legal_name'], $data['tax_info']['tin'], $data['tax_info']['address'] ?? ''),
    );
}

beforeEach(function (): void {
    $driver = Mockery::mock(PdfDriver::class);
    $driver->shouldReceive('generatePdf')->andReturnUsing(static fn (string $html, ?string $header, ?string $footer, PdfOptions $options): string => "%PDF-1.7\n" . $html);
    app()->instance('laravel-pdf.driver.browsershot', $driver);
    $this->generator = new SpatieTaxWorksheetWriter;

    $this->affiliate = Affiliate::create([
        'code' => 'TAX-' . uniqid(),
        'name' => 'Tax Test Affiliate',
        'contact_email' => 'tax@example.com',
        'status' => Active::class,
        'commission_type' => CommissionType::Percentage,
        'commission_rate' => 1000,
        'currency' => 'USD',
    ]);
});

describe('SpatieTaxWorksheetWriter', function (): void {
    describe('generate', function (): void {
        test('generates tax document and returns path', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 150000,
                'tax_info' => [
                    'legal_name' => 'John Doe',
                    'address' => '123 Main St',
                    'tin' => '123-45-6789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));

            expect($result)->toContain('tax-documents/2024/');
            expect($result)->toContain('1099-NEC-2024-' . $this->affiliate->id . '-');
            expect($result)->toEndWith('.pdf');

            Storage::disk('affiliate-tax-documents')->assertExists($result);
            expect(Storage::disk('affiliate-tax-documents')->get($result))->toStartWith('%PDF-');
            expect(Storage::disk('affiliate-tax-documents')->getVisibility($result))->toBe('private');

            $second = $this->generator->write(taxWorksheetRequest($data));
            expect($second)->not->toBe($result);
            Storage::disk('affiliate-tax-documents')->assertExists([$result, $second]);
            expect(Storage::disk('affiliate-tax-documents')->getVisibility($second))->toBe('private');
        });

        test('stores document in year-specific folder', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2023,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'Jane Smith',
                    'tin' => '987654321',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));

            expect($result)->toStartWith('tax-documents/2023/');
        });
    });

    describe('Worksheet content generation', function (): void {
        test('renders payer, recipient, amount and worksheet disclaimer', function (): void {
            Storage::fake('affiliate-tax-documents');

            config([
                'affiliates.tax.payer_info' => [
                    'name' => 'Test Company Inc',
                    'address' => '456 Business Blvd',
                    'tin' => '98-7654321',
                ],
            ]);

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 1234567,
                'tax_info' => [
                    'legal_name' => 'John Q. Public',
                    'address' => '789 Affiliate Ave, Suite 100',
                    'tin' => '123456789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));
            $content = Storage::disk('affiliate-tax-documents')->get($result);

            expect($content)->toContain('Test Company Inc');
            expect($content)->toContain('456 Business Blvd', 'John Q. Public', '789 Affiliate Ave, Suite 100', '$12,345.67', 'not an official IRS filing', 'Tax Year: 2024');
        });

        test('handles missing address gracefully', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'No Address Person',
                    'tin' => '123456789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));
            $content = Storage::disk('affiliate-tax-documents')->get($result);

            expect($content)->toContain('Address: </p>');
        });
    });

    describe('TIN masking', function (): void {
        test('masks SSN format correctly', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'SSN Person',
                    'tin' => '123-45-6789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));
            $content = Storage::disk('affiliate-tax-documents')->get($result);

            expect($content)->toContain('***-**-6789');
            expect($content)->not->toContain('123-45-6789');
        });

        test('masks SSN without dashes correctly', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'SSN Person',
                    'tin' => '123456789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));
            $content = Storage::disk('affiliate-tax-documents')->get($result);

            expect($content)->toContain('***-**-6789');
        });

        test('masks EIN format correctly', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'Business Entity',
                    'tin' => '12-3456789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));
            $content = Storage::disk('affiliate-tax-documents')->get($result);

            expect($content)->toContain('***-**-6789');
        });

        test('handles short TIN', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'Short TIN',
                    'tin' => '12345678',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));
            $content = Storage::disk('affiliate-tax-documents')->get($result);

            expect($content)->toContain('***-**-5678');
        });
    });

    describe('storage configuration', function (): void {
        test('stores on the affiliate tax documents disk', function (): void {
            Storage::fake('affiliate-tax-documents');

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'Custom Disk Test',
                    'tin' => '123456789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));

            Storage::disk('affiliate-tax-documents')->assertExists($result);
        });

        test('defaults to local disk when not configured', function (): void {
            Storage::fake('affiliate-tax-documents');

            config(['affiliates.tax.storage_disk' => null]);

            $data = [
                'affiliate' => $this->affiliate,
                'year' => 2024,
                'total_amount' => 100000,
                'tax_info' => [
                    'legal_name' => 'Local Disk Test',
                    'tin' => '123456789',
                ],
            ];

            $result = $this->generator->write(taxWorksheetRequest($data));

            Storage::disk('affiliate-tax-documents')->assertExists($result);
        });
    });
    test('rejects invalid worksheet identities and refuses unrelated file deletion', function (): void {
        Storage::fake('affiliate-tax-documents');
        Storage::disk('affiliate-tax-documents')->put('unrelated/private.pdf', 'private data');

        $request = new TaxWorksheetRequest('../foreign', 2024, 70000, 'USD', new TaxRecipientDetails('Recipient', '123456789'));

        expect(fn () => $this->generator->write($request))->toThrow(InvalidArgumentException::class)
            ->and(fn () => $this->generator->delete('unrelated/private.pdf'))->toThrow(InvalidArgumentException::class);
        Storage::disk('affiliate-tax-documents')->assertExists('unrelated/private.pdf');
    });

    test('rejects remote drivers before sending sensitive data', function (): void {
        config(['affiliates.tax.pdf_driver' => 'cloudflare']);
        $request = new TaxWorksheetRequest((string) $this->affiliate->getKey(), 2024, 70000, 'USD', new TaxRecipientDetails('Recipient', '123456789'));

        expect(fn () => $this->generator->write($request))->toThrow(RuntimeException::class, 'local PDF driver');
    });

    test('rejects invalid renderer content', function (): void {
        Storage::fake('affiliate-tax-documents');
        $driver = Mockery::mock(PdfDriver::class);
        $driver->shouldReceive('generatePdf')->andReturn('not a PDF');
        app()->instance('laravel-pdf.driver.browsershot', $driver);

        $request = new TaxWorksheetRequest((string) $this->affiliate->getKey(), 2024, 70000, 'USD', new TaxRecipientDetails('Recipient', '123456789'));

        expect(fn () => $this->generator->write($request))->toThrow(RuntimeException::class, 'did not return a PDF');
        expect(Storage::disk('affiliate-tax-documents')->allFiles())->toBe([]);
    });
});

test('renders a real private tax worksheet with Browsershot', function (): void {
    $chromePath = getenv('AFFILIATE_PDF_CHROME');
    $nodeModulesPath = getenv('AFFILIATE_PDF_NODE_MODULES');
    $pdftotextPath = (new ExecutableFinder)->find('pdftotext');
    $this->assertTrue(is_string($chromePath) && $chromePath !== '' && is_executable($chromePath), 'AFFILIATE_PDF_CHROME must point to an executable Chrome or Chromium binary to render a real PDF.');
    $this->assertTrue(is_string($nodeModulesPath) && $nodeModulesPath !== '' && is_dir($nodeModulesPath . '/puppeteer'), 'AFFILIATE_PDF_NODE_MODULES must point to a node_modules directory containing puppeteer to render a real PDF.');
    $this->assertTrue(is_string($pdftotextPath), 'The pdftotext binary must be installed to verify rendered PDF content.');

    Storage::fake('affiliate-tax-documents');
    config(['affiliates.tax.pdf_driver' => 'browsershot', 'affiliates.tax.storage_disk' => 'local']);
    app()->instance('laravel-pdf.driver.browsershot', new BrowsershotDriver([
        'chrome_path' => $chromePath,
        'node_modules_path' => $nodeModulesPath,
        'no_sandbox' => true,
    ]));

    $path = $this->generator->write(new TaxWorksheetRequest(
        (string) $this->affiliate->getKey(),
        2024,
        123456,
        'USD',
        new TaxRecipientDetails('Synthetic PDF Recipient', '123-45-6789', '123 Test Street'),
        'Synthetic review notes',
    ));

    $disk = Storage::disk('affiliate-tax-documents');
    $bytes = $disk->get($path);
    expect($bytes)->toStartWith('%PDF-')
        ->and(mb_trim($bytes))->toEndWith('%%EOF')
        ->and($disk->getVisibility($path))->toBe('private');

    $process = new Process(['pdftotext', $disk->path($path), '-']);
    $process->mustRun();

    expect($process->getOutput())->toContain('Synthetic PDF Recipient')
        ->toContain('***-**-6789')
        ->toContain('$1,234.56')
        ->toContain('not an official IRS filing')
        ->toContain('Synthetic review notes')
        ->not->toContain('123-45-6789');
});
