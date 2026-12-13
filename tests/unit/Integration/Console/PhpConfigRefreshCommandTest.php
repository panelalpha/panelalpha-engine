<?php

namespace Tests\Integration\Console;

use App\Models\Domain as DomainModel;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project\PhpHosting\FpmStack;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Artisan;
use ReflectionClass;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

class PhpConfigRefreshCommandTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();

        $this->root = sys_get_temp_dir() . '/pa-php-config-refresh-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/engine/templates/user/default/project/php', 0777, true);
        file_put_contents($this->root . '/engine/templates/user/default/project/php/versions-available', "8.3\n");

        $this->app->instance(System::class, $this->fakeSystem());
        $this->setCurrentWebserver('openlitespeed');
    }

    protected function tearDown(): void
    {
        $this->setCurrentWebserver(null);
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_an_existing_project_gains_the_error_log_directives(): void
    {
        $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");
        $this->projectFile('alice', '8.3', 'fpm/pool.d/www.conf', "[www]\nuser = 1001\n");

        $exit = Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Refreshing the PHP config of 'alice'...", $output);
        $this->assertStringContainsString('PHP directives written.', $output);
        $this->assertStringContainsString(
            "log_errors = On\nerror_log = /var/log/php/php_error.log\nuser_ini.cache_ttl = 3\n",
            $this->projectFile('alice', '8.3', 'default.ini')
        );
        $this->assertStringContainsString(
            "catch_workers_output = yes\ndecorate_workers_output = no\n",
            $this->projectFile('alice', '8.3', 'fpm/pool.d/www.conf')
        );
        $this->assertContains(
            Privileged::files()->changeOwner('1001:1001', $this->root . '/engine/users/alice/log/php'),
            $this->system()->commands
        );
    }

    public function test_a_container_project_is_skipped_without_failing_the_run(): void
    {
        $this->makeUser('bob', ['template' => 'dind', 'UID' => 1002, 'GID' => 1002]);

        $exit = Artisan::call('projects:php-config:refresh', ['--all' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Not a PHP hosting project; nothing to refresh.', $output);
        $this->assertSame([], $this->system()->commands);
    }

    public function test_the_description_says_changed_handlers_are_reloaded(): void
    {
        $command = Artisan::all()['projects:php-config:refresh'];

        $this->assertStringContainsString('reload the PHP handlers whose configuration changed', $command->getDescription());
    }

    /**
     * An update rewrote the ini of a running lsphp, which kept the sendmail_path it started with: the site's mail
     * left as no-reply@ until something restarted PHP.
     */
    public function test_a_running_handler_whose_ini_changed_is_restarted(): void
    {
        $this->hostingAccount('alice', 1001, ['8.3']);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");

        $exit = Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('PHP directives written; reloaded PHP 8.3.', $output);
        $this->assertSame(['lsphp83'], $this->restartedServices());
    }

    public function test_a_project_whose_config_is_already_current_is_not_restarted(): void
    {
        $this->hostingAccount('alice', 1001, ['8.3']);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");
        Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);
        $this->system()->processes = [];

        $exit = Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('PHP directives already current.', $output);
        $this->assertSame([], $this->system()->processes);
    }

    /** Handlers run per domain version: an installed version no domain uses has none to restart. */
    public function test_only_the_versions_the_project_serves_are_restarted(): void
    {
        file_put_contents($this->root . '/engine/templates/user/default/project/php/versions-available', "8.3\n8.2\n");
        $this->hostingAccount('alice', 1001, ['8.2', '8.2']);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");
        $this->projectFile('alice', '8.2', 'default.ini', "max_execution_time = 600\n");

        Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);

        $this->assertSame(['lsphp82'], $this->restartedServices());
    }

    public function test_lsphp_is_not_restarted_for_an_fpm_pool_it_does_not_read(): void
    {
        $this->hostingAccount('alice', 1001, ['8.3']);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");
        Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);
        $this->system()->processes = [];
        $this->projectFile('alice', '8.3', 'fpm/pool.d/www.conf', "[www]\n");

        $output = $this->refresh(['--project' => 'alice']);

        $this->assertStringContainsString('PHP directives written. No running PHP handler reads them.', $output);
        $this->assertSame([], $this->system()->processes);
    }

    public function test_php_fpm_is_restarted_when_only_its_pool_changed(): void
    {
        $this->setCurrentWebserver('apache');
        $this->hostingAccount('alice', 1001, ['8.3']);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");
        Artisan::call('projects:php-config:refresh', ['--project' => 'alice']);
        $this->system()->processes = [];
        $this->projectFile('alice', '8.3', 'fpm/pool.d/www.conf', "[www]\n");

        $output = $this->refresh(['--project' => 'alice']);

        $this->assertStringContainsString('reloaded PHP 8.3.', $output);
        $this->assertCount(1, $this->system()->processes);
        $this->assertSame(FpmStack::reloadConfigScript('8.3'), end($this->system()->processes[0]));
    }

    /** The update runs this over every account: one handler that cannot restart must not fail it or stop the run. */
    public function test_a_handler_that_fails_to_restart_is_a_warning_and_the_run_goes_on(): void
    {
        $this->setCurrentWebserver('apache');
        $this->system()->failProcesses = true;
        $this->hostingAccount('alice', 1001, ['8.3']);
        $this->hostingAccount('carol', 1003, ['8.3']);
        $this->projectFile('alice', '8.3', 'default.ini', "max_execution_time = 600\n");
        $this->projectFile('carol', '8.3', 'default.ini', "max_execution_time = 600\n");

        $exit = Artisan::call('projects:php-config:refresh', ['--all' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString("Could not reload PHP 8.3 of 'alice', which keeps its old PHP configuration until it restarts", $output);
        $this->assertStringContainsString("Could not reload PHP 8.3 of 'carol'", $output);
        $this->assertStringContainsString('user_ini.cache_ttl = 3', $this->projectFile('carol', '8.3', 'default.ini'));
    }

    /** @param array<string, mixed> $options */
    private function refresh(array $options): string
    {
        Artisan::call('projects:php-config:refresh', $options);

        return Artisan::output();
    }

    /** @param list<string> $domainVersions one domain per entry */
    private function hostingAccount(string $username, int $uid, array $domainVersions): User
    {
        $user = $this->makeUser($username, ['template' => 'default', 'UID' => $uid, 'GID' => $uid]);
        foreach ($domainVersions as $i => $version) {
            $domain = "{$username}{$i}.example.test";
            DomainModel::make([
                'user_id' => $user->id,
                'domain' => $domain,
                'type' => $i === 0 ? 'main' : 'addon',
                'details' => ['document_root' => "/{$domain}/public_html", 'php_version' => $version],
            ])->save();
        }

        return $user;
    }

    /** @return list<string> services the account containers were told to restart */
    private function restartedServices(): array
    {
        $services = [];
        foreach ($this->system()->processes as $argv) {
            $services[] = (string) end($argv);
        }

        return $services;
    }

    private function setCurrentWebserver(?string $webserver): void
    {
        (new ReflectionClass(Webserver::class))->getProperty('currentWebserver')->setValue(null, $webserver);
    }

    private function projectFile(string $username, string $version, string $relative, ?string $contents = null): string
    {
        $path = $this->root . "/engine/users/{$username}/php/{$version}/{$relative}";
        if ($contents !== null) {
            if (!is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }
            file_put_contents($path, $contents);
        }

        return (string) file_get_contents($path);
    }

    private function system(): System
    {
        return app(System::class);
    }

    private function fakeSystem(): System
    {
        return new class ($this->root) extends System {
            /** @var list<list<string>> */
            public array $commands = [];

            /** @var list<list<string>> */
            public array $processes = [];

            public bool $failProcesses = false;

            public function __construct(private string $root)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root . '/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->commands[] = (array) $cmd;

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->processes[] = (array) $cmd;
                $process = new Process([$this->failProcesses ? 'false' : 'true']);
                $process->run();

                return $process;
            }
        };
    }
}
