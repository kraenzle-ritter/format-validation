<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\Tools;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Process\ExecutableFinder;

/**
 * A working folder for a test that makes, copies and damages files, removed
 * afterwards; tools found on the PATH only. A test that needs a tool is
 * incomplete without it.
 */
abstract class TestCase extends PHPUnitTestCase
{
    protected string $workDir;

    protected function setUp(): void
    {
        parent::setUp();
        Tools::reset();
        $this->workDir = sys_get_temp_dir().'/format-validation-'.uniqid();
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Tools::reset();
        $this->remove($this->workDir);
        parent::tearDown();
    }

    protected static function fixturePath(string $fixture = ''): string
    {
        return __DIR__.'/fixtures'.($fixture === '' ? '' : '/'.$fixture);
    }

    protected function requireTool(string $name): void
    {
        if ((new ExecutableFinder)->find($name) === null) {
            $this->markTestIncomplete("{$name} not installed");
        }
    }

    /** A copy of a fixture under the given name (by default its own). */
    protected function fixture(string $fixture, ?string $name = null): string
    {
        $path = $this->workDir.'/'.($name ?? uniqid().'-'.$fixture);
        copy(self::fixturePath($fixture), $path);

        return $path;
    }

    protected function file(string $name, string $content): string
    {
        $path = $this->workDir.'/'.uniqid().'-'.$name;
        file_put_contents($path, $content);

        return $path;
    }

    /** The first `$bytes` of a fixture, under the given name. */
    protected function truncated(string $fixture, string $name, int $bytes): string
    {
        $path = $this->workDir.'/'.$name;
        file_put_contents($path, substr((string) file_get_contents(self::fixturePath($fixture)), 0, $bytes));

        return $path;
    }

    /** The first `$bytes` of a file, under the given name. */
    protected function cut(string $source, string $name, int $bytes): string
    {
        $path = $this->workDir.'/'.$name;
        file_put_contents($path, substr((string) file_get_contents($source), 0, $bytes));

        return $path;
    }

    private function remove(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            /** @var SplFileInfo $entry */
            $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }
}
