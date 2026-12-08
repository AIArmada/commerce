<?php

declare(strict_types=1);

namespace AIArmada\Commerce\Tests\Growth;

use AIArmada\Growth\Support\ExperimentMetricsRequestMemo;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

final class ExperimentMetricsRequestMemoTest extends TestCase
{
    public function test_request_memo_isolates_buckets_keys_and_requests_and_disables_console_caching(): void
    {
        $previous = Container::getInstance();
        $app = new class extends Application
        {
            public bool $console = false;

            public function runningInConsole(): bool
            {
                return $this->console;
            }
        };

        try {
            $memo = new ExperimentMetricsRequestMemo;
            $single = 'growth.aggregate_metrics';
            $batch = 'growth.aggregate_metrics.batch';

            $this->assertNull($memo->get($single, 'owner-a'));
            $memo->put($single, 'owner-a', ['count' => 1]);

            $first = Request::create('/');
            $app->instance('request', $first);

            $this->assertNull($memo->get($single, 'owner-a'));
            $first->attributes->set($single, 'invalid');
            $memo->put($single, 'owner-a', ['count' => 1]);
            $memo->put($single, 'owner-b', ['count' => 2]);
            $memo->put($batch, 'owner-a', ['count' => 3]);

            $this->assertSame(['count' => 1], $memo->get($single, 'owner-a'));
            $this->assertSame(['count' => 2], $memo->get($single, 'owner-b'));
            $this->assertSame(['count' => 3], $memo->get($batch, 'owner-a'));
            $this->assertNull($memo->get($batch, 'owner-b'));

            $app->instance('request', Request::create('/next'));
            $this->assertNull($memo->get($single, 'owner-a'));
            $this->assertNull($memo->get($batch, 'owner-a'));

            $app->instance('request', $first);
            $app->console = true;
            $this->assertNull($memo->get($single, 'owner-a'));
            $memo->put($single, 'owner-a', ['count' => 99]);
            $app->console = false;
            $this->assertSame(['count' => 1], $memo->get($single, 'owner-a'));
        } finally {
            Container::setInstance($previous);
        }
    }
}
