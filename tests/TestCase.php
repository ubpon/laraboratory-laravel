<?php

namespace Laboratory\Monitoring\Tests;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Laboratory\Monitoring\MonitoringServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Sleep::fake();
        Http::preventStrayRequests();
    }

    protected function getPackageProviders($app): array
    {
        return [MonitoringServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('laboratory.enabled', true);
        $app['config']->set('laboratory.endpoint', 'https://lab.test');
        $app['config']->set('laboratory.project_key', 'lab_live_testtoken123');
        $app['config']->set('laboratory.environment', 'testing');
        $app['config']->set('laboratory.release', 'v1.0.0');
        $app['config']->set('laboratory.cache_store', 'array');
        $app['config']->set('cache.default', 'array');
    }
}
