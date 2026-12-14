<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\LiteSpeedStack;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A LiteSpeed account runs one lsphp per PHP version its domains use, restarted whole for any change.
 */
class LiteSpeedStackServicesTest extends TestCase
{
    /** @var list<string|array<int, string>> */
    public array $processes = [];

    /** @var list<string> */
    public array $copied = [];

    public ?string $projectDir = null;

    protected function tearDown(): void
    {
        Mockery::close();
        if ($this->projectDir !== null) {
            (new Process(['rm', '-rf', $this->projectDir]))->run();
        }
        parent::tearDown();
    }

    public function test_the_stack_renders_from_the_litespeed_templates_with_no_init_scripts(): void
    {
        [$stack, $project] = $this->stack([]);

        $this->assertSame('Dockerfile-ls', $stack->dockerfileTemplateName());
        $this->assertSame('docker-compose.yml-ls', $stack->composeTemplateName());
        $this->assertSame([], $stack->entrypointInitScripts($project));
    }

    public function test_one_lsphp_runs_per_php_version_the_domains_use(): void
    {
        [$stack, $project] = $this->stack([
            $this->domain('one.example.test', '8.3'),
            $this->domain('two.example.test', '8.3'),
            $this->domain('static.example.test', null),
            $this->domain('legacy.example.test', '7.4'),
        ], "PHP_LSAPI_CHILDREN=12\nPHP_LSAPI_MAX_REQUESTS=700");

        $services = $stack->services($project);

        $this->assertSame(['lsphp83', 'lsphp74'], array_map(static fn ($service): string => $service->name, $services));
        $this->assertSame(
            'exec runuser -u alice -- env LSPHP_ENABLE_USER_INI=on PHP_LSAPI_CHILDREN=12 PHP_LSAPI_MAX_REQUESTS=700 '
                .'/usr/local/lsws/lsphp83/bin/lsphp -b *:9083',
            $services[0]->command,
        );
        $this->assertStringEndsWith('/usr/local/lsws/lsphp74/bin/lsphp -b *:9074', $services[1]->command);
    }

    public function test_every_plan_variable_reaches_lsphp(): void
    {
        [$stack, $project] = $this->stack(
            [$this->domain('one.example.test', '8.3')],
            "PHP_LSAPI_CHILDREN=10\nPHP_LSAPI_MAX_REQUESTS=500\nPHP_LSAPI_MAX_IDLE=60\nTRIAL_DISABLE=exec,shell_exec",
        );

        $this->assertSame(
            'exec runuser -u alice -- env LSPHP_ENABLE_USER_INI=on PHP_LSAPI_CHILDREN=10 PHP_LSAPI_MAX_REQUESTS=500 '
                .'PHP_LSAPI_MAX_IDLE=60 TRIAL_DISABLE=exec,shell_exec /usr/local/lsws/lsphp83/bin/lsphp -b *:9083',
            $stack->services($project)[0]->command,
        );
    }

    public function test_a_value_the_shell_would_split_is_quoted_and_a_bad_name_is_skipped(): void
    {
        [$stack, $project] = $this->stack(
            [$this->domain('one.example.test', '8.3')],
            "# trial plan\nPHP_LSAPI_CHILDREN = 4\nNOTE=two words; rm -rf ~\nBAD-NAME=x\n1ST=y\nQUOTE=it's",
        );

        $this->assertSame(
            'exec runuser -u alice -- env LSPHP_ENABLE_USER_INI=on PHP_LSAPI_CHILDREN=4 '
                ."'NOTE=two words; rm -rf ~' 'QUOTE=it'\\''s' PHP_LSAPI_MAX_REQUESTS=5000 "
                .'/usr/local/lsws/lsphp83/bin/lsphp -b *:9083',
            $stack->services($project)[0]->command,
        );
    }

    public function test_an_account_without_php_domains_runs_no_lsphp(): void
    {
        [$stack, $project] = $this->stack([$this->domain('static.example.test', null)]);

        $this->assertSame([], $stack->services($project));
    }

    public function test_a_reload_restarts_the_versions_lsphp_in_the_php_container(): void
    {
        [$stack, $project] = $this->stack([]);

        $stack->restartPhpHandler($project, '8.3');
        $stack->reloadPhpHandler($project, '8.2');

        $this->assertSame([
            Privileged::accountContainer('alice')->exec(['bash', '/entrypoint-runner.sh', 'restart', 'lsphp83']),
            Privileged::accountContainer('alice')->exec(['bash', '/entrypoint-runner.sh', 'restart', 'lsphp82']),
        ], $this->processes);
    }

    /**
     * A domain's .user.ini save restarted lsphp, and every other visitor got 503 while one request held a worker. lsphp
     * reads the file again within the 3 s cache its ini sets, so nothing is restarted.
     */
    public function test_a_user_ini_change_leaves_lsphp_running_when_its_ini_holds_the_short_cache(): void
    {
        [$stack, $project] = $this->stack([]);
        $this->phpIni('8.3', "max_execution_time = 600\nuser_ini.cache_ttl = 3\nlog_errors = On\n", "memory_limit=256M\n");

        $stack->reloadPhpHandler($project, '8.3');

        $this->assertSame([], $this->processes, 'lsphp was restarted for a .user.ini change');
    }

    public function test_a_user_ini_change_leaves_lsphp_running_without_a_custom_ini(): void
    {
        [$stack, $project] = $this->stack([]);
        $this->phpIni('8.4', "user_ini.cache_ttl = 3\n", null);

        $stack->reloadPhpHandler($project, '8.4');

        $this->assertSame([], $this->processes);
    }

    /** An ini the refresh has not reached keeps PHP's five minute cache, so lsphp still restarts to read the file. */
    public function test_a_user_ini_change_restarts_lsphp_whose_ini_lacks_the_short_cache(): void
    {
        $cases = [
            'no line' => ["max_execution_time = 600\n", "memory_limit=256M\n"],
            'a longer cache' => ["user_ini.cache_ttl = 300\n", null],
            'two values' => ["user_ini.cache_ttl = 3\nuser_ini.cache_ttl = 300\n", null],
            'raised in the custom ini' => ["user_ini.cache_ttl = 3\n", "user_ini.cache_ttl=600\n"],
            'no default ini' => [null, null],
        ];
        foreach ($cases as $case => [$default, $custom]) {
            $this->processes = [];
            [$stack, $project] = $this->stack([]);
            $this->phpIni('8.2', $default, $custom);

            $stack->reloadPhpHandler($project, '8.2');

            $this->assertSame(
                [Privileged::accountContainer('alice')->exec(['bash', '/entrypoint-runner.sh', 'restart', 'lsphp82'])],
                $this->processes,
                $case,
            );
        }
    }

    /** A php.ini change is read only when lsphp starts, so it still restarts whatever the cache. */
    public function test_a_php_ini_change_still_restarts_lsphp(): void
    {
        [$stack, $project] = $this->stack([]);
        $this->phpIni('8.3', "user_ini.cache_ttl = 3\n", null);

        $stack->restartPhpHandler($project, '8.3');
        $stack->reloadPhpConfig($project, '8.3');

        $restart = Privileged::accountContainer('alice')->exec(['bash', '/entrypoint-runner.sh', 'restart', 'lsphp83']);
        $this->assertSame([$restart, $restart], $this->processes);
    }

    public function test_the_short_cache_is_read_from_the_versions_own_files(): void
    {
        $this->projectDir = sys_get_temp_dir().'/pa-ls-stack-'.bin2hex(random_bytes(4));
        mkdir($this->projectDir.'/php/8.3', 0777, true);
        file_put_contents($this->projectDir.'/php/8.3/default.ini', "user_ini.cache_ttl = 3\n");

        $this->assertTrue(LiteSpeedStack::readsUserIniWithinSeconds($this->projectDir, '8.3'));
        $this->assertFalse(LiteSpeedStack::readsUserIniWithinSeconds($this->projectDir, '8.4'));
        $this->assertFalse(LiteSpeedStack::readsUserIniWithinSeconds($this->projectDir, '../8.3'));
    }

    public function test_the_settings_are_the_accounts_redis_settings(): void
    {
        [$stack, $project] = $this->stack([]);

        $stack->applySettings($project);
        $stack->waitForAllRunning($project, 1, 0);

        $this->assertSame(["maxmemory 32mb\n"], $this->copied);
    }

    /**
     * @param  list<DomainModel>  $domains
     * @return array{0: LiteSpeedStack, 1: PhpHosting}
     */
    private function stack(array $domains, ?string $lsphpSettings = null): array
    {
        $model = Mockery::mock(ModelsUser::class)->makePartial();
        $model->username = 'alice';
        $model->setDetails(array_filter(['template' => 'default', 'lsphp_settings' => $lsphpSettings]));
        $model->shouldReceive('getDomains')->andReturn($domains);
        $model->shouldReceive('getRedisConfig')->andReturn(['maxmemory' => '32mb']);
        $system = $this->system();

        return [new LiteSpeedStack($system, $model), new PhpHosting(new ProjectAggregate($system, $model))];
    }

    /** The version's default.ini and custom.ini in the project dir; null leaves a file out. */
    private function phpIni(string $version, ?string $default, ?string $custom): void
    {
        if ($this->projectDir !== null) {
            (new Process(['rm', '-rf', $this->projectDir]))->run();
        }
        $this->projectDir = sys_get_temp_dir().'/pa-ls-stack-'.bin2hex(random_bytes(4));
        $dir = "{$this->projectDir}/alice/php/{$version}";
        mkdir($dir, 0777, true);
        foreach (['default.ini' => $default, 'custom.ini' => $custom] as $file => $contents) {
            if ($contents !== null) {
                file_put_contents("{$dir}/{$file}", $contents);
            }
        }
    }

    private function domain(string $name, ?string $phpVersion): DomainModel
    {
        $domain = new DomainModel();
        $domain->domain = $name;
        $domain->setDetails(array_filter(['document_root' => "/{$name}/public_html", 'php_version' => $phpVersion]));

        return $domain;
    }

    private function system(): System
    {
        $test = $this;

        return new class ($test) extends System {
            public function __construct(private readonly LiteSpeedStackServicesTest $test) {}

            public function projectDirPath(string $username): string
            {
                return ($this->test->projectDir ?? sys_get_temp_dir().'/pa-ls-stack-absent').'/'.$username;
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if (is_array($cmd) && LocalRoot::action($cmd) === 'files.copy') {
                    $this->test->copied[] = (string) file_get_contents(LocalRoot::values($cmd)[0]);

                    return FakeProcess::ok();
                }
                if (is_array($cmd) && LocalRoot::action($cmd) === 'account-container.exec') {
                    $this->test->processes[] = $cmd;
                }

                return FakeProcess::forCommand($cmd);
            }
        };
    }
}
