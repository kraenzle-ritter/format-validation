<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\FormatValidation;
use KraenzleRitter\FormatValidation\FormatValidationServiceProvider;
use KraenzleRitter\FormatValidation\Tools;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * In a Laravel application the tool paths and timeouts come from
 * `config('format-validation')`, as Anton and Lotte keep them.
 */
final class ServiceProviderTest extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [FormatValidationServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('format-validation.binaries', ['qpdf' => '/no/qpdf', 'verapdf' => null]);
        $app['config']->set('format-validation.timeout', 7);
    }

    protected function tearDown(): void
    {
        Tools::reset();
        parent::tearDown();
    }

    public function test_the_configured_tool_paths_are_used(): void
    {
        $this->assertNull(Tools::find('qpdf'), 'the configured path, which does not exist');
    }

    public function test_the_validation_is_a_singleton_with_the_configured_timeouts(): void
    {
        $validation = $this->app->make(FormatValidation::class);

        $this->assertSame($validation, $this->app->make(FormatValidation::class));
        $this->assertSame(7, $validation->timeout(FormatValidation::QUICK));
        $this->assertSame(3600, $validation->timeout(FormatValidation::DEEP), 'the default where none is configured');
    }
}
