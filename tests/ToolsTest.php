<?php

declare(strict_types=1);

namespace KraenzleRitter\FormatValidation\Tests;

use KraenzleRitter\FormatValidation\Tools;

/**
 * Where the tools are: a configured path wins and is never replaced by one
 * on the PATH; without one, the PATH.
 */
final class ToolsTest extends TestCase
{
    public function test_a_tool_is_found_on_the_path(): void
    {
        $this->requireTool('sh');

        $this->assertNotNull(Tools::find('sh'));
        $this->assertNull(Tools::find('no-such-tool-anywhere'));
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
