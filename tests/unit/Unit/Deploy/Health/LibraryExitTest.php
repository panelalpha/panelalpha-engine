<?php

namespace Tests\Unit\Deploy\Health;

use App\Lib\Deploy\Health\CliUsage;
use App\Lib\Deploy\Health\LibraryExit;
use App\System\Project\Dind\AppHealth;
use PHPUnit\Framework\TestCase;

/**
 * A library deployed as an application: package.json has no start script, the Node recipe starts index.js, which only
 * loads the module, and the container exits 0 without a word, over and over. Monitoring saw it as "Health unknown,
 * exits cleanly" for expressjs/express, signed together with command-line tools that print their help.
 */
class LibraryExitTest extends TestCase
{
    /** expressjs/express on the Node recipe, as `docker compose logs --timestamps` printed it on a deploy. */
    private const SILENT = <<<'TXT'
app-1  | 2026-12-10T16:28:45.647393516Z [panelalpha] start: serve
app-1  | 2026-12-10T16:28:47.517731359Z [panelalpha] start: serve
app-1  | 2026-12-10T16:28:49.006617493Z [panelalpha] start: serve
TXT;

    private const LOOP = AppHealth::RESTART_LOOP_TITLE.' Docker reports app (Restarting (0) 33 seconds ago). '
        .'Nothing answered on any published port because the process keeps exiting. '
        .'Read the container output; the reason it exits is there.';

    public function test_only_the_engine_stage_markers_or_nothing_is_printing_nothing(): void
    {
        $this->assertTrue(LibraryExit::printedNothing(self::SILENT));
        $this->assertTrue(LibraryExit::printedNothing(''));
        $this->assertTrue(LibraryExit::printedNothing("app-1  |\napp-1  | 2026-12-10T16:28:45Z \n"));
    }

    public function test_any_line_of_the_program_is_printing_something(): void
    {
        $this->assertFalse(LibraryExit::printedNothing(self::SILENT."\napp-1  | 2026-12-10T16:28:50.1Z Listening on 3000"));
        $this->assertFalse(LibraryExit::printedNothing('Done in 0.2s'));
    }

    /** Output that could not be read says nothing about what the program printed. */
    public function test_unread_output_is_not_printing_nothing(): void
    {
        $this->assertFalse(LibraryExit::printedNothing(null));
    }

    public function test_the_application_loop_of_a_silent_library_gains_the_sentence(): void
    {
        $checks = [['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => self::LOOP]];

        $explained = AppHealth::withLibraryExit($checks, self::SILENT, true);

        $this->assertNotNull($explained);
        $this->assertStringStartsWith(LibraryExit::MARK, $explained['sentence']);
        $this->assertSame(self::LOOP.' '.$explained['sentence'], $explained['checks'][0]['message']);
        $this->assertNull(AppHealth::withLibraryExit($explained['checks'], self::SILENT, true), 'explained once');
        $this->assertNull(AppHealth::withCliUsage($explained['checks'], "Usage:\n  x [command]\nCommands:\n  serve   Serve\n"), 'one explanation');
    }

    public function test_an_application_a_talking_program_or_a_crash_is_left_alone(): void
    {
        $checks = [['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => self::LOOP]];
        $crash = [['message' => str_replace('Restarting (0)', 'Restarting (1)', self::LOOP)] + $checks[0]];

        $this->assertNull(AppHealth::withLibraryExit($checks, self::SILENT, false), 'not a library');
        $this->assertNull(AppHealth::withLibraryExit($checks, self::SILENT."\napp-1  | done", true), 'it printed something');
        $this->assertNull(AppHealth::withLibraryExit($checks, null, true), 'output not read');
        $this->assertNull(AppHealth::withLibraryExit($crash, self::SILENT, true), 'exit 1 is a crash');
    }

    public function test_a_later_look_keeps_the_library_sentence_while_it_still_exits_cleanly(): void
    {
        $plain = [['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => self::LOOP]];
        $crash = [['message' => str_replace('Restarting (0)', 'Restarting (1)', self::LOOP)] + $plain[0]];
        $explained = AppHealth::withLibraryExit($plain, self::SILENT, true)['checks'] ?? [];

        $this->assertSame($explained, AppHealth::keepingCliUsage($plain, $explained));
        $this->assertSame($crash, AppHealth::keepingCliUsage($crash, $explained));
        $this->assertStringNotContainsString(CliUsage::MARK, $explained[0]['message']);
    }
}
