<?php

declare(strict_types=1);

use AIArmada\Orders\Features\Documents\Actions\GenerateInvoice;
use AIArmada\Orders\Models\Order;
use AIArmada\Orders\Runtime\OrderDocumentRenderer;
use AIArmada\Orders\States\Completed;
use Spatie\LaravelPdf\Facades\Pdf;
use Spatie\LaravelPdf\PdfBuilder;
use Symfony\Component\HttpFoundation\StreamedResponse;

describe('GenerateInvoice Action', function (): void {
    describe('Invoice Generation', function (): void {
        it('can save invoice to path', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-INV1-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $action = new GenerateInvoice;
            $path = storage_path('app/test-invoice.pdf');

            // Mock the PDF facade to avoid actual file generation
            $mockBuilder = Mockery::mock(PdfBuilder::class);
            $mockBuilder->shouldReceive('format')->andReturnSelf();
            $mockBuilder->shouldReceive('margins')->andReturnSelf();
            $mockBuilder->shouldReceive('name')->andReturnSelf();
            $mockBuilder->shouldReceive('save')->with($path)->andReturnSelf();

            Pdf::shouldReceive('view')->andReturn($mockBuilder);

            $result = $action->save($order, $path);

            expect($result)->toBe($path);
        });

        it('falls back to html download when puppeteer runtime is unavailable', function (): void {
            $order = Order::create([
                'order_number' => 'ORD-INV2-' . uniqid(),
                'status' => Completed::class,
                'currency' => 'MYR',
                'subtotal' => 10000,
                'grand_total' => 10000,
            ]);

            $action = new GenerateInvoice;

            $response = $action->download((string) $order->getKey());

            expect($response)->toBeInstanceOf(StreamedResponse::class)
                ->and((string) $response->headers->get('content-type'))->toContain('text/html')
                ->and((string) $response->headers->get('content-disposition'))->toContain('.html');
        });
    });
});

it('delegates invoice rendering to the registered runtime renderer', function (): void {
    $order = Order::create([
        'order_number' => 'ORD-DRIVER-' . uniqid(),
        'status' => Completed::class,
        'currency' => 'MYR',
        'subtotal' => 10000,
        'grand_total' => 10000,
    ]);

    $renderer = Mockery::mock(OrderDocumentRenderer::class);
    $renderer->shouldReceive('save')
        ->once()
        ->with('orders::pdf.invoice', 'invoice-' . $order->order_number, Mockery::on(
            static fn (array $data): bool => ($data['documentTitle'] ?? null) === 'Invoice',
        ), 'invoice.pdf')
        ->andReturn('invoice.pdf');

    app()->instance(OrderDocumentRenderer::class, $renderer);

    expect((new GenerateInvoice)->save($order, 'invoice.pdf'))->toBe('invoice.pdf');
});
