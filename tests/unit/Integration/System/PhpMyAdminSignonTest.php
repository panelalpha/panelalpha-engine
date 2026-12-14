<?php

namespace Tests\Integration\System;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * phpMyAdmin's Log out, and a session that ended, send the browser to signon.php with no token. A redirect to `..`
 * would land on the project's own website, out of phpMyAdmin, and nothing under /phpmyadmin/ opens without a session,
 * so it answers there itself.
 */
class PhpMyAdminSignonTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/pa-pma-signon-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/sessions', 0700, true);
        // CLI keeps no header list, so the status the script set is reported once it has exited.
        file_put_contents(
            $this->dir . '/status.php',
            '<?php register_shutdown_function(static function (): void { fwrite(STDERR, "status=" . var_export(http_response_code(), true)); });',
        );
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @return array{0: string, 1: string} the body and the HTTP status the script answered with */
    private function signonWithoutToken(): array
    {
        $process = new Process([
            PHP_BINARY,
            '-d', 'session.save_path=' . $this->dir . '/sessions',
            '-d', 'auto_prepend_file=' . $this->dir . '/status.php',
            dirname(__DIR__, 4) . '/phpmyadmin-users/signon.php',
        ], $this->dir);
        $process->mustRun();

        return [$process->getOutput(), $process->getErrorOutput()];
    }

    public function test_without_a_token_it_answers_itself_instead_of_sending_the_browser_to_the_website(): void
    {
        [$body, $status] = $this->signonWithoutToken();

        $this->assertStringEndsWith('status=200', $status);
        $this->assertStringContainsString('You are signed out of phpMyAdmin.', $body);
        $this->assertStringContainsString('Open it again from your control panel.', $body);
    }
}
