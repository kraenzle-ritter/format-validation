<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Where the tools are: a path configured per tool, else the PATH. A
 * configured path that is not executable means the tool is missing; it is
 * never looked for elsewhere, so a server says which binary it means.
 *
 * Process-wide, as the checks are called statically too; the service
 * provider fills it from `config('format-validation.binaries')`.
 */
final class Tools
{
    /** @var array<string, string> tool => configured path */
    private static array $paths = [];

    /** @var array<string, string|null> tool => found path */
    private static array $found = [];

    /**
     * @param  array<string, mixed>  $paths  tool => path; blank or null entries mean the PATH
     */
    public static function configure(array $paths): void
    {
        self::$paths = array_filter(
            array_map(fn (mixed $path): string => is_string($path) ? trim($path) : '', $paths),
            fn (string $path): bool => $path !== '',
        );
        self::$found = [];
    }

    /** The tool's binary, or null where it is missing. */
    public static function find(string $name): ?string
    {
        if (array_key_exists($name, self::$paths)) {
            return is_executable(self::$paths[$name]) ? self::$paths[$name] : null;
        }

        return self::$found[$name] ??= (new ExecutableFinder)->find($name);
    }

    /** Forget the configured paths and what was found. */
    public static function reset(): void
    {
        self::$paths = [];
        self::$found = [];
    }
}
