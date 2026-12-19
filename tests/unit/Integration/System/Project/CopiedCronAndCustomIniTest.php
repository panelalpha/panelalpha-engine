<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\MaintenanceMode;
use App\System\Projects;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A clone or a staging copy starts with its source's custom php.ini and its cron jobs disabled, which live in the project
 * directory beside the home, and a copy given its source's maintenance window has the page its vhosts name.
 */
class CopiedCronAndCustomIniTest extends TestCase
{
    private const CRONTAB = "MAILTO=\"\"\n# nightly\n*/5 * * * * /bin/sh /entrypoint-init.d/cron-run L2Jpbi90cnVl\n"
        ."#suspended# 0 3 * * * php /app/cleanup.php\n";

    private string $root;

    /** @var list<string> every command the system was asked to run, as one line */
    private array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-copied-cron-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/engine/users/src/crontabs', 0777, true);
        mkdir($this->root.'/engine/users/src/php/8.3', 0777, true);
        mkdir($this->root.'/engine/users/src/php/8.4', 0777, true);
        mkdir($this->root.'/engine/users/dest', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_the_copy_gets_each_custom_ini_of_its_source(): void
    {
        file_put_contents($this->root.'/engine/users/src/php/8.3/custom.ini', "max_execution_time=111\n");
        $system = $this->system();

        $this->project($system, 'dest')->copyCustomIniFrom($this->project($system, 'src'));

        $this->assertSame("max_execution_time=111\n", file_get_contents($this->root.'/engine/users/dest/php/8.3/custom.ini'));
    }

    /** Every job is behind `# `, settings and comments stay as they were, and the jobs come back as the API lists them. */
    public function test_the_copy_gets_the_crontab_of_its_source_with_every_job_disabled(): void
    {
        file_put_contents($this->root.'/engine/users/src/crontabs/www-data', self::CRONTAB);
        $system = $this->system();

        $jobs = $this->project($system, 'dest')->copyCronDisabledFrom($this->project($system, 'src'));

        $this->assertSame(
            "MAILTO=\"\"\n# nightly\n# */5 * * * * /bin/sh /entrypoint-init.d/cron-run L2Jpbi90cnVl\n# 0 3 * * * php /app/cleanup.php\n",
            file_get_contents($this->root.'/engine/users/dest/crontabs/www-data'),
        );
        $this->assertSame(['*/5 * * * * /bin/true', '0 3 * * * php /app/cleanup.php'], $jobs);
        $this->assertNotEmpty(array_filter($this->commands, fn (string $line): bool => str_contains($line, '2001:2002')
            && str_contains($line, $this->root.'/engine/users/dest/crontabs/www-data')));
    }

    /** The template writes an empty file of its own; nothing is written over it, nor for a version the source never set. */
    public function test_an_empty_crontab_or_custom_ini_is_left_to_the_template(): void
    {
        file_put_contents($this->root.'/engine/users/src/crontabs/www-data', "\n");
        file_put_contents($this->root.'/engine/users/src/php/8.4/custom.ini', '');
        $system = $this->system();

        $this->assertSame([], $this->project($system, 'dest')->copyCronDisabledFrom($this->project($system, 'src')));
        $this->project($system, 'dest')->copyCustomIniFrom($this->project($system, 'src'));

        $this->assertFileDoesNotExist($this->root.'/engine/users/dest/crontabs/www-data');
        $this->assertFileDoesNotExist($this->root.'/engine/users/dest/php/8.4/custom.ini');
        $this->assertFileDoesNotExist($this->root.'/engine/users/dest/php/8.3/custom.ini');
    }

    /** cron runs a crontab only for the account that owns it, and the copied config is given to www-data as a whole. */
    public function test_the_copied_project_config_leaves_the_crontab_owned_by_the_account(): void
    {
        $system = $this->system();

        $this->project($system, 'dest')->copyProjectConfigFrom($this->project($system, 'src'));

        $wwwData = $this->lastIndexOf(static fn (string $line): bool => str_contains($line, 'www-data:www-data'));
        $account = $this->lastIndexOf(fn (string $line): bool => str_contains($line, '2001:2002') && str_contains($line, $this->root.'/engine/users/dest/crontabs/www-data'));
        $this->assertNotNull($wwwData);
        $this->assertNotNull($account, implode("\n", $this->commands));
        $this->assertGreaterThan($wwwData, $account);
    }

    public function test_a_copy_in_a_maintenance_window_gets_its_page_before_its_vhosts(): void
    {
        $system = $this->system();
        $copy = $this->model('dest');
        $copy->setDetails(['maintenance_enabled' => true, 'maintenance_page_html' => '<p>Back soon</p>']);

        MaintenanceMode::writePageOfCopy($copy, $system);

        $this->assertSame('<p>Back soon</p>', file_get_contents($this->root.'/engine/webserver-config/maintenance/dest.html'));
    }

    public function test_a_copy_without_a_window_gets_no_page(): void
    {
        MaintenanceMode::writePageOfCopy($this->model('dest'), $this->system());

        $this->assertFileDoesNotExist($this->root.'/engine/webserver-config/maintenance/dest.html');
    }

    /**
     * The template keeps a custom.ini already there but writes the crontab's jobs back without its comments, so the
     * disabled crontab goes in after it and before the start.
     */
    public function test_the_copy_destination_takes_the_ini_and_page_before_its_template_and_the_crontab_after(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 5).'/core/app/System/Projects.php');
        $create = substr($source, (int) strpos($source, 'private function createCopyDestination('));
        $create = substr($create, 0, (int) strpos($create, "\n    }\n"));

        $this->assertMatchesRegularExpression(
            '/configureQuota\(\);.*copyCustomIniFrom\(\$copy->sourceProject\);.*writePageOfCopy\(\$copy->dest, .*createFromTemplate\(\);.*copyCronDisabledFrom\(\$copy->sourceProject\);.*->start\(\);/s',
            $create,
        );
    }

    public function test_the_copy_warnings_name_each_disabled_job(): void
    {
        $warnings = new \ReflectionMethod(Projects::class, 'cronJobsDisabled');
        $source = (string) file_get_contents(dirname(__DIR__, 5).'/core/app/System/Projects.php');

        $this->assertSame([], $warnings->invoke(null, []));
        $this->assertSame(
            ["The source's cron jobs were copied disabled, so the copy does not run them beside its source: "
                .'*/5 * * * * /bin/true; 0 3 * * * php /app/cleanup.php. Add a job to the copy again to run it there.'],
            $warnings->invoke(null, ['*/5 * * * * /bin/true', '0 3 * * * php /app/cleanup.php']),
        );
        $this->assertStringContainsString('...self::cronJobsDisabled($copy->disabledCronJobs)]', $source);
    }

    private function lastIndexOf(callable $matches): ?int
    {
        $found = null;
        foreach ($this->commands as $index => $line) {
            if ($matches($line)) {
                $found = $index;
            }
        }

        return $found;
    }

    private function project(System $system, string $username): Project
    {
        return new Project($system, $this->model($username));
    }

    private function model(string $username): ModelsUser
    {
        $model = new ModelsUser;
        $model->username = $username;
        $model->status = 'active';
        $model->setDetails(['template' => 'default', 'UID' => 2001, 'GID' => 2002]);

        return $model;
    }

    private function system(): System
    {
        $record = function (array|string $cmd): void {
            $this->commands[] = implode(' ', (array) $cmd);
        };

        return new class($this->root, $record) extends System
        {
            public function __construct(private string $root, private \Closure $record) {}

            public function engineDirPath(): string
            {
                return $this->root.'/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                ($this->record)($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                ($this->record)($cmd);

                return new Process(['true']);
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function fileGetContents(string $path): string
                    {
                        return (string) file_get_contents($path);
                    }

                    public function filePutContents(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        file_put_contents($path, $contents);
                    }

                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        @mkdir(dirname($path), 0777, true);
                        file_put_contents($path, $contents);
                    }
                };
            }
        };
    }
}
