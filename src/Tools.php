<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation;

/**
 * Where the tools are: a path configured per tool, else the PATH and the
 * usual directories. A configured path that is not executable means the tool
 * is missing; it is never looked for elsewhere, so a server says which binary
 * it means.
 *
 * The lookup never starts a process: it asks `is_executable()` in each
 * directory. Symfony's ExecutableFinder falls back to `command -v` in a shell
 * for a tool it does not find, and under load such a fork failed and the tool
 * was taken for missing (anton, lindau media-53). The usual directories come
 * after the PATH because cron runs a job with `/usr/bin:/bin`, which leaves
 * out a self-built ImageMagick in `/usr/local/bin`. Only a tool found is
 * remembered; one installed later is found on the next look.
 *
 * Process-wide, as the checks are called statically too; the service
 * provider fills it from `config('format-validation.binaries')`.
 */
final class Tools
{
    /** Searched after the PATH, in this order. */
    public const UsualDirectories = ['/usr/local/bin', '/usr/bin', '/bin'];

    /** @var array<string, string> tool => configured path */
    private static array $paths = [];

    /** @var array<string, string> tool => found path */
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

        if (isset(self::$found[$name])) {
            return self::$found[$name];
        }

        $path = self::lookUp($name);
        if ($path !== null) {
            self::$found[$name] = $path;
        }

        return $path;
    }

    /** Forget the configured paths and what was found. */
    public static function reset(): void
    {
        self::$paths = [];
        self::$found = [];
    }

    /**
     * A name with a slash is a path and taken as it is; a bare name is looked
     * for in each directory of the PATH, then in the usual ones.
     */
    private static function lookUp(string $name): ?string
    {
        if ($name === '') {
            return null;
        }
        if (str_contains($name, '/')) {
            return self::executable($name) ? $name : null;
        }

        $directories = array_filter(explode(PATH_SEPARATOR, (string) getenv('PATH')), fn (string $directory): bool => $directory !== '');
        foreach (array_unique([...$directories, ...self::UsualDirectories]) as $directory) {
            $candidate = rtrim($directory, '/').'/'.$name;
            if (self::executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function executable(string $path): bool
    {
        return is_file($path) && is_executable($path);
    }
}
