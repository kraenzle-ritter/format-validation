<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\Tools;

/**
 * Where the tools are: a configured path wins and is never replaced by one
 * on the PATH; without one, the PATH and the usual directories.
 */
final class ToolsTest extends TestCase
{
    public function test_a_tool_is_found_on_the_path(): void
    {
        $this->requireTool('sh');

        $this->assertNotNull(Tools::find('sh'));
        $this->assertNull(Tools::find('no-such-tool-anywhere'));
    }

    public function test_a_tool_outside_the_path_is_found_in_the_usual_directories(): void
    {
        $this->requireTool('sh');
        $path = getenv('PATH');
        // As cron runs a job: a short PATH that leaves out /usr/local/bin,
        // where a self-built ImageMagick lives. Here nothing at all.
        putenv('PATH='.$this->workDir);

        try {
            $found = Tools::find('sh');
        } finally {
            putenv('PATH='.$path);
        }

        $this->assertNotNull($found);
        $this->assertContains(dirname($found), Tools::UsualDirectories);
    }

    public function test_a_path_as_name_is_taken_as_it_is(): void
    {
        $script = $this->file('mytool', "#!/bin/sh\nexit 0\n");
        chmod($script, 0755);

        $this->assertSame($script, Tools::find($script));
        $this->assertNull(Tools::find($this->workDir.'/no-such-tool'));
    }

    public function test_a_tool_found_later_is_found(): void
    {
        $path = getenv('PATH');
        putenv('PATH='.$this->workDir.PATH_SEPARATOR.$path);

        try {
            $this->assertNull(Tools::find('installed-later'));
            $script = $this->workDir.'/installed-later';
            file_put_contents($script, "#!/bin/sh\nexit 0\n");
            chmod($script, 0755);

            $this->assertSame($script, Tools::find('installed-later'), 'a missing tool is looked for again');
        } finally {
            putenv('PATH='.$path);
        }
    }

    public function test_a_configured_path_wins(): void
    {
        $script = $this->file('mytool', "#!/bin/sh\nexit 0\n");
        chmod($script, 0755);

        Tools::configure(['sh' => $script, 'blank' => '', 'unset' => null]);

        $this->assertSame($script, Tools::find('sh'));
    }

    public function test_a_configured_path_that_is_not_executable_means_missing(): void
    {
        $this->requireTool('sh');

        Tools::configure(['sh' => $this->workDir.'/no-sh']);

        $this->assertNull(Tools::find('sh'), 'not the sh on the PATH');
    }

    public function test_reset_forgets_the_configuration(): void
    {
        $this->requireTool('sh');
        Tools::configure(['sh' => $this->workDir.'/no-sh']);

        Tools::reset();

        $this->assertNotNull(Tools::find('sh'));
    }
}
