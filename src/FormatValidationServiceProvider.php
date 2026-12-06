<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * In a Laravel application: the tool paths from
 * `config('format-validation.binaries')`, the timeouts from
 * `format-validation.timeout` and `deep_timeout`, the application's log.
 * Whether a file is validated at all and what an invalid one does at
 * ingest stays the application's.
 */
final class FormatValidationServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(FormatValidation::class, fn ($app): FormatValidation => new FormatValidation(
            (int) $app['config']->get('format-validation.timeout', 120),
            (int) $app['config']->get('format-validation.deep_timeout', 3600),
            $app->make(LoggerInterface::class),
        ));
    }

    public function boot(): void
    {
        Tools::configure((array) $this->app['config']->get('format-validation.binaries', []));
    }
}
