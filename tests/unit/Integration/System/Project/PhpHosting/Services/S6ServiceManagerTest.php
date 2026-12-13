<?php

namespace Tests\Integration\System\Project\PhpHosting\Services;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\FpmApacheStack;
use App\System\Project\PhpHosting\FpmStack;
use App\System\Project\PhpHosting\LiteSpeedStack;
use App\System\Project\PhpHosting\Services\RunnerServiceManager;
use App\System\Project\PhpHosting\Services\S6ServiceManager;
use App\System\Project\PhpHosting\Services\Service;
use App\System\Services\Webserver;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;

class S6ServiceManagerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/pa-php-s6-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/users/alice', 0777, true);
        // The real template, so its own services are what render() must keep.
        symlink(dirname(__DIR__, 7) . '/templates', $this->root . '/templates');
        $this->setCurrentWebserver('nginx');
    }

    protected function tearDown(): void
    {
        $this->setCurrentWebserver(null);
        (new Process(['rm', '-rf', $this->root]))->run();
        parent::tearDown();
    }

    public function test_the_template_ships_redis_and_cron_as_services(): void
    {
        $dir = $this->root . '/templates/user/default/project/services';

        foreach (['redis', 'cron'] as $service) {
            $this->assertFileExists("{$dir}/{$service}/run");
            $this->assertTrue(is_executable("{$dir}/{$service}/run"), "{$service}/run must be executable for s6");
        }
        $this->assertFileDoesNotExist($this->root . '/templates/user/default/project/entrypoint-runner.sh');
    }

    public function test_an_account_rendered_before_s6_keeps_the_runner(): void
    {
        $project = $this->project();
        $this->assertFalse(S6ServiceManager::manages($project));
        $this->assertInstanceOf(RunnerServiceManager::class, $project->services());

        mkdir($this->projectDir() . '/services');
        $this->assertTrue(S6ServiceManager::manages($project));
        $this->assertInstanceOf(S6ServiceManager::class, $project->services());
    }

    public function test_handlers_become_services_and_the_templates_own_stay(): void
    {
        $dir = $this->projectDir();
        foreach (['redis', 'cron', 'php-fpm7.4'] as $service) {
            mkdir("{$dir}/services/{$service}", 0777, true);
            file_put_contents("{$dir}/services/{$service}/run", "#!/bin/sh\n");
        }
        mkdir("{$dir}/entrypoint.d");
        file_put_contents("{$dir}/entrypoint.d/php-fpm7.4.sh", "exec php-fpm7.4 -F\n");
        file_put_contents("{$dir}/entrypoint-runner.sh", "#!/bin/bash\n");

        (new S6ServiceManager($this->project()))->write([new Service('php-fpm8.4', 'exec php-fpm8.4 -F')]);

        $run = (string) file_get_contents("{$dir}/services/php-fpm8.4/run");
        $this->assertStringStartsWith("#!/bin/bash\n", $run);
        $this->assertStringEndsWith("echo \$\$ > sid\nexec php-fpm8.4 -F\n", $run);
        exec('bash -n -c ' . escapeshellarg($run) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame('0755', substr(sprintf('%o', fileperms("{$dir}/services/php-fpm8.4/run")), -4));
        // Workers a master left behind would hold its port: finish kills the session.
        $finish = (string) file_get_contents("{$dir}/services/php-fpm8.4/finish");
        $this->assertStringContainsString('[ "$4" = "$sid" ] && [ "${p#/proc/}" != "$$" ] && kill -9 "${p#/proc/}"', $finish);
        exec('sh -n -c ' . escapeshellarg($finish) . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, implode("\n", $out));
        $this->assertSame('0755', substr(sprintf('%o', fileperms("{$dir}/services/php-fpm8.4/finish")), -4));
        $this->assertDirectoryDoesNotExist("{$dir}/services/php-fpm7.4", 'a version no domain uses any more is dropped');
        $this->assertDirectoryExists("{$dir}/services/redis");
        $this->assertDirectoryExists("{$dir}/services/cron");
        $this->assertDirectoryDoesNotExist("{$dir}/entrypoint.d");
        $this->assertFileDoesNotExist("{$dir}/entrypoint-runner.sh");
    }

    /** A master killed with -9 leaves its workers behind, in the session s6 gave the service. */
    public function test_finish_kills_what_is_left_of_the_session(): void
    {
        $dir = $this->projectDir();
        (new S6ServiceManager($this->project()))->write([new Service('php-fpm8.4', 'exec php-fpm8.4 -F')]);
        $finish = "{$dir}/services/php-fpm8.4/finish";

        $leader = new Process(['setsid', 'sh', '-c', 'echo $$ > sid; sleep 60 >/dev/null 2>&1 & echo $! > orphan'], $dir);
        $leader->run();
        $outsider = new Process(['sleep', '60']);
        $outsider->start();
        $orphan = (int) file_get_contents("{$dir}/orphan");
        $this->assertTrue($this->alive($orphan));

        (new Process(['sh', $finish], $dir))->run();

        $this->assertFalse($this->alive($orphan), 'the worker the leader left is killed');
        $this->assertTrue($outsider->isRunning(), 'nothing outside the session is touched');
        $this->assertFileDoesNotExist("{$dir}/sid");
        $outsider->stop(0);
    }

    /**
     * s6 kills a finish that outlives its deadline, which can leave an Apache master alive, unsupervised, holding its
     * pid file. The session id stays until the session is gone, and a run kills what the last session left before it
     * starts.
     */
    public function test_a_run_kills_what_a_finish_cut_short_left_of_the_last_session(): void
    {
        $dir = $this->projectDir();
        (new S6ServiceManager($this->project()))->write([new Service('apache2', 'exec sleep 60')]);
        $service = "{$dir}/services/apache2";

        $leader = new Process(['setsid', 'sh', '-c', 'echo $$ > sid; sleep 60 >/dev/null 2>&1 & echo $! > orphan'], $service);
        $leader->run();
        $orphan = (int) file_get_contents("{$service}/orphan");
        $this->assertTrue($this->alive($orphan));
        $outsider = new Process(['sleep', '60']);
        $outsider->start();

        $run = new Process(['setsid', 'bash', "{$service}/run"], $service);
        $run->start();
        $deadline = microtime(true) + 10;
        while ($this->alive($orphan) && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $this->assertFalse($this->alive($orphan), 'what the last session left is killed before the service starts again');
        $this->assertTrue($outsider->isRunning(), 'nothing outside the session is touched');
        $this->assertTrue($run->isRunning(), 'the new run goes on to start the service');
        $run->stop(0);
        $outsider->stop(0);
    }

    /** The id is removed only after the session's processes, so a finish killed halfway leaves it for the next run. */
    public function test_finish_drops_the_session_id_only_after_the_session(): void
    {
        $dir = $this->projectDir();
        (new S6ServiceManager($this->project()))->write([new Service('php-fpm8.4', 'exec php-fpm8.4 -F')]);
        $finish = (string) file_get_contents("{$dir}/services/php-fpm8.4/finish");

        $this->assertGreaterThan(strpos($finish, 'done'), strpos($finish, 'rm -f sid'));
        $this->assertStringNotContainsString('$(cat "$p/stat"', $finish, 'one process per /proc entry outlasts s6\'s finish deadline');
    }

    public function test_apache_runs_in_the_foreground_as_a_service(): void
    {
        $project = $this->project();
        $stack = new FpmApacheStack($project->system(), $project->userModel());
        mkdir($this->projectDir() . '/services');
        $services = new S6ServiceManager($project);

        $this->assertSame([], $services->bootScripts($stack->services($project)));
        $this->assertArrayNotHasKey('20-apache.sh', $stack->entrypointInitScripts($project));
        $services->write($stack->services($project));

        $run = (string) file_get_contents($this->projectDir() . '/services/apache2/run');
        $this->assertStringContainsString('. /etc/apache2/envvars', $run);
        $this->assertStringEndsWith("rm -f \"\$APACHE_PID_FILE\"\nexec apache2 -DFOREGROUND\n", $run, 'a pid file a restart kept refuses the start');
        $this->assertDirectoryDoesNotExist($this->projectDir() . '/entrypoint.d');
    }

    public function test_restart_and_cron_reload_go_through_s6_once_the_account_is_on_it(): void
    {
        $system = $this->system();
        $project = $this->project($system);
        file_put_contents($project->composeFilePath(), "services:\n  php:\n    image: test\n");
        mkdir($this->projectDir() . '/services');
        $system->journal = [];

        $project->phpRuntime()->restartPhpHandler('8.4');
        $project->reloadCron();
        $project->syncServices();

        $container = Privileged::accountContainer($project->username());
        $this->assertSame($container->exec(['bash', '-c', FpmStack::restartScript(new S6ServiceManager($project), '8.4')]), $system->journal[0]);
        $this->assertSame($container->exec(['s6-svc', '-r', '/run/service/cron']), $system->journal[1]);
        $this->assertSame($container->exec(['sh', '-c', S6ServiceManager::syncScript()]), $system->journal[2]);
        $this->assertStringNotContainsString('entrypoint-runner', implode("\n", array_merge(...$system->journal)));
    }

    public function test_lsphp_restarts_through_s6_and_nothing_stray_is_looked_for(): void
    {
        $system = $this->system();
        $project = $this->project($system);
        mkdir($this->projectDir() . '/services');
        $system->journal = [];

        (new LiteSpeedStack($system, $project->userModel()))->restartPhpHandler($project, '8.4');

        $this->assertSame(
            [Privileged::accountContainer($project->username())->exec(['sh', '-c', S6ServiceManager::restartScriptFor('lsphp84')])],
            $system->journal
        );
        // s6 starts nothing it does not supervise, so the main process pattern goes unused.
        $this->assertSame(
            S6ServiceManager::restartScriptFor('php-fpm8.4'),
            (new S6ServiceManager($project))->restartScript('php-fpm8.4', '^php-fpm: master')
        );
        $this->assertSame([], (new S6ServiceManager($project))->bootScripts([new Service('a', 'b', ['x.sh' => 'y'])]));
    }

    public function test_scripts_are_valid_sh(): void
    {
        $fpm = FpmStack::restartScript(new S6ServiceManager($this->project()), '8.4');
        foreach ([S6ServiceManager::syncScript(), S6ServiceManager::restartScriptFor('lsphp84'), $fpm] as $script) {
            exec('sh -n -c ' . escapeshellarg($script) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
        }
    }

    public function test_restart_reports_a_service_that_is_not_there_before_touching_anything(): void
    {
        $this->assertStringStartsWith(
            '[ -f /etc/s6/account/php-fpm8.3/run ] || exit ' . FpmStack::EXIT_NOT_MANAGED,
            FpmStack::restartScript(new S6ServiceManager($this->project()), '8.3')
        );
    }

    /** s6-svscan keeps its own state in .s6-svscan; only the dirs sync retired may be removed. */
    public function test_sync_removes_only_what_it_retired(): void
    {
        $script = S6ServiceManager::syncScript();

        $this->assertStringContainsString('mv "$d" /run/service/.retired-$n-$$', $script);
        $this->assertStringEndsWith(<<<'SH'
            s6-svscanctl -an /run/service
            for d in /etc/s6/account/*/; do
              [ -d "$d" ] || continue
              n=$(basename "$d")
              i=0; until s6-svok /run/service/$n || [ $i -ge 50 ]; do sleep 0.1; i=$((i+1)); done
              s6-svc -u /run/service/$n
            done
            i=0
            while [ $i -lt 50 ]; do
              up=0
              for d in /run/service/.retired-*/; do
                if [ -d "$d" ] && s6-svok "$d"; then up=1; fi
              done
              [ $up = 1 ] || break
              sleep 0.1; i=$((i+1))
            done
            for d in /run/service/.retired-*/; do
              [ -d "$d" ] && ! s6-svok "$d" && rm -rf "$d"
            done
            true
            SH, $script);
        $this->assertStringNotContainsString('/run/service/.*', $script);
    }

    /**
     * s6-svscan stops a retired service's supervisor after sync has asked it
     * to. Sync waits for that, so the dir goes in the same sync, but never
     * for more than 5s in all; a dir still supervised then is left.
     */
    public function test_sync_waits_briefly_for_retired_supervisors_before_removing(): void
    {
        $src = $this->root . '/account';
        $scan = $this->root . '/service';
        $bin = $this->root . '/bin';
        mkdir("{$src}/php-fpm8.3", 0777, true);
        file_put_contents("{$src}/php-fpm8.3/run", "#!/bin/sh\n");
        mkdir("{$scan}/php-fpm8.4", 0777, true);
        mkdir("{$scan}/.s6-svscan");
        foreach (['.retired-php-fpm8.1-7', '.retired-php-fpm8.2-7'] as $stuck) {
            mkdir("{$scan}/{$stuck}");
            touch("{$scan}/{$stuck}/stuck");
        }
        mkdir($bin);
        // A retired dir stays supervised for its first three checks, then its supervisor is gone.
        file_put_contents("{$bin}/s6-svok", <<<'SH'
            #!/bin/sh
            [ -d "$1" ] || exit 1
            case "$1" in *.retired-*) ;; *) exit 0 ;; esac
            [ -f "$1/stuck" ] && exit 0
            n=$(cat "$1/checks" 2>/dev/null || echo 0)
            echo $((n + 1)) > "$1/checks"
            [ "$n" -lt 3 ]
            SH);
        file_put_contents("{$bin}/s6-svc", "#!/bin/sh\nexit 0\n");
        file_put_contents("{$bin}/s6-svscanctl", "#!/bin/sh\nexit 0\n");
        file_put_contents("{$bin}/sleep", "#!/bin/sh\necho \"\$1\" >> {$this->root}/sleeps\n");
        foreach (['s6-svok', 's6-svc', 's6-svscanctl', 'sleep'] as $tool) {
            chmod("{$bin}/{$tool}", 0755);
        }

        $script = str_replace(['/etc/s6/account', '/run/service'], [$src, $scan], S6ServiceManager::syncScript());
        $sync = new Process(['sh', '-c', $script], null, ['PATH' => $bin . ':' . getenv('PATH')]);
        $sync->run();
        $sleeps = file("{$this->root}/sleeps", FILE_IGNORE_NEW_LINES) ?: [];

        $this->assertSame(0, $sync->getExitCode(), $sync->getErrorOutput());
        $this->assertDirectoryExists("{$scan}/php-fpm8.3");
        $this->assertDirectoryDoesNotExist("{$scan}/php-fpm8.4");
        $this->assertSame([], glob("{$scan}/.retired-php-fpm8.4-*"), 'removed in the same sync once its supervisor let go');
        $this->assertDirectoryExists("{$scan}/.retired-php-fpm8.1-7", 'still supervised when the wait ran out');
        $this->assertDirectoryExists("{$scan}/.retired-php-fpm8.2-7", 'still supervised when the wait ran out');
        $this->assertDirectoryExists("{$scan}/.s6-svscan");
        $this->assertSame(array_fill(0, 50, '0.1'), $sleeps, 'one 5s wait for the whole sync, not one per dir');
    }

    public function test_a_name_that_is_not_a_plain_word_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        S6ServiceManager::restartScriptFor('x; rm -rf /');
    }

    public function test_a_name_with_a_trailing_newline_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        S6ServiceManager::restartScriptFor("php-fpm\n");
    }

    private function alive(int $pid): bool
    {
        usleep(200000);
        $stat = @file_get_contents("/proc/{$pid}/stat");

        // A zombie has nobody to reap it here, and is as dead as it gets.
        return $stat !== false && !str_contains(substr($stat, strrpos($stat, ')') + 1, 3), 'Z');
    }

    private function setCurrentWebserver(?string $webserver): void
    {
        (new \ReflectionClass(Webserver::class))->getProperty('currentWebserver')->setValue(null, $webserver);
    }

    private function projectDir(): string
    {
        return $this->root . '/users/alice';
    }

    private function project(?System $system = null): PhpHosting
    {
        $model = new ModelsUser();
        $model->username = 'alice';
        $model->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $model->setRelation('domains', new \Illuminate\Database\Eloquent\Collection());
        $runtime = (new ProjectAggregate($system ?? $this->system(), $model))->runtime();
        $this->assertInstanceOf(PhpHosting::class, $runtime);

        return $runtime;
    }

    /** Runs file commands for real, without the broker; records and skips compose. */
    private function system(): System
    {
        return new class ($this->root) extends System {
            /** @var list<list<string>> */
            public array $journal = [];

            public function __construct(private string $engineRoot)
            {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->engineRoot . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return $this->runProcess($cmd, $env, $timeout)->getOutput();
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? array_values($cmd) : ['sh', '-c', LocalRoot::line($cmd)];
                if (preg_match('/\A(compose|account-container)\./', (string) LocalRoot::action($argv)) === 1) {
                    $this->journal[] = $argv;
                    $argv = ['true'];
                }
                $process = new Process(LocalRoot::argv($argv));
                $process->run(null, [
                    'PA_ROOT_LOCAL_ROOTS' => json_encode(['engine' => $this->engineRoot, 'homes' => $this->engineRoot . '/home'], JSON_THROW_ON_ERROR),
                ]);

                return $process;
            }
        };
    }
}
