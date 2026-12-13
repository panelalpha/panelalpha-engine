<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\System\Project\PhpHosting\EnvironmentSetup;
use PHPUnit\Framework\TestCase;

/**
 * A rebuild copies the project template again (every PHP webserver switch rebuilds every project): what the project
 * wrote for itself must not be replaced by the template's empty files.
 */
class EnvironmentSetupKeptFilesTest extends TestCase
{
    private string $projectDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectDir = sys_get_temp_dir() . '/pa-kept-files-' . bin2hex(random_bytes(4));
        mkdir($this->projectDir . '/php/8.3', 0777, true);
        mkdir($this->projectDir . '/php/8.4', 0777, true);
        mkdir($this->projectDir . '/php/ext/ioncube', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->projectDir));
        parent::tearDown();
    }

    public function test_a_rebuild_keeps_the_custom_php_ini_of_each_version_that_has_one(): void
    {
        file_put_contents($this->projectDir . '/php/8.3/custom.ini', "memory_limit=512M\n");
        file_put_contents($this->projectDir . '/php/8.4/default.ini', "display_errors=Off\n");

        $this->assertSame(
            ['crontabs/www-data', 'php/8.3/custom.ini'],
            EnvironmentSetup::keptFiles($this->projectDir),
        );
    }

    public function test_an_empty_custom_php_ini_is_kept_too_and_a_new_project_keeps_only_the_crontab(): void
    {
        $this->assertSame(['crontabs/www-data'], EnvironmentSetup::keptFiles($this->projectDir));

        touch($this->projectDir . '/php/8.4/custom.ini');

        $this->assertSame(['crontabs/www-data', 'php/8.4/custom.ini'], EnvironmentSetup::keptFiles($this->projectDir));
    }
}
