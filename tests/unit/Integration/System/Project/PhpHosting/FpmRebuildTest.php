<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Models\Domain;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\FpmRebuild;
use App\System\Project\PhpHosting\FpmStack;
use App\System\Services\Webserver;
use Mockery;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\TestCase;

/**
 * A rebuild renders each version's pool again; this is what puts it in force on the running php-fpm. The account's
 * php-fpm is played by the host double: which masters run, which pools php-fpm refuses, and what a restart brings up.
 */
class FpmRebuildTest extends TestCase
{
    private const REFUSAL = "[13-Dec-2026 22:30:26] ALERT: [pool www] pm.max_children must be a positive value\n"
        ."[13-Dec-2026 22:30:26] ERROR: failed to post process the configuration\n"
        ."[13-Dec-2026 22:30:26] ERROR: FPM initialization failed\n";

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-fpm-rebuild-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/templates/user/default/project/php', 0777, true);
        file_put_contents($this->root.'/templates/user/default/project/php/versions-available', "8.4\n8.3\n");
        $this->setWebserver('nginx-proxy');
    }

    protected function tearDown(): void
    {
        $this->setWebserver(null);
        exec('rm -rf '.escapeshellarg($this->root));
        Mockery::close();
        parent::tearDown();
    }

    /** The saved pool settings reached the file and stayed out of force: the same master kept its old pool. */
    public function test_a_rebuild_that_changed_the_pool_reloads_the_running_master_in_place(): void
    {
        [$host, $project] = $this->account(['8.4']);
        $this->pool($host, '8.4', "pm = dynamic\npm.max_children = 5\n");
        $host->running = ['8.4' => true];

        $rebuild = FpmRebuild::before($project);
        $this->pool($host, '8.4', "pm = static\npm.max_children = 1\n");
        $rebuild?->apply();

        $this->assertSame(['test 8.4', 'running 8.4', 'reload 8.4'], $host->handlerJournal());
    }

    public function test_a_rebuild_that_changed_nothing_leaves_the_running_master_alone(): void
    {
        [$host, $project] = $this->account(['8.4']);
        $this->pool($host, '8.4', "pm = dynamic\n");
        $host->running = ['8.4' => true];

        $rebuild = FpmRebuild::before($project);
        $this->pool($host, '8.4', "pm = dynamic\n");
        $rebuild?->apply();

        $this->assertSame(['running 8.4'], $host->handlerJournal());
    }

    /**
     * Told to reload into a pool it refuses, php-fpm exits, and the next start of the account (a container restart, a
     * webserver switch) found nothing to start: 503 with every status saying live. The pool it had is put back.
     */
    public function test_a_pool_php_fpm_refuses_is_put_back_and_fails_the_rebuild_naming_why(): void
    {
        [$host, $project] = $this->account(['8.4']);
        $this->pool($host, '8.4', "pm = dynamic\npm.max_children = 5\n");
        $host->running = ['8.4' => true];
        $host->refused = ['8.4' => true];

        $rebuild = FpmRebuild::before($project);
        $this->pool($host, '8.4', "pm = dynamic\npm.max_children = 0\n");
        try {
            $rebuild?->apply();
            $this->fail('A refused pool must fail the rebuild.');
        } catch (\RuntimeException $e) {
            $this->assertSame(
                'php-fpm8.4 refuses the PHP 8.4 pool settings, so the pool it had is kept: [pool www] pm.max_children must be a positive value',
                $e->getMessage()
            );
        }

        $this->assertSame("pm = dynamic\npm.max_children = 5\n", $this->readPool($host, '8.4'));
        $this->assertSame(['test 8.4', 'running 8.4'], $host->handlerJournal(), 'the running master is not signalled');
    }

    /** A master that could not start on the old pool: a corrected pool and a rebuild bring it back. */
    public function test_a_served_version_whose_master_is_not_running_is_started(): void
    {
        [$host, $project] = $this->account(['8.4']);
        $this->pool($host, '8.4', "pm = dynamic\npm.max_children = 0\n");
        $host->running = ['8.4' => false];

        $rebuild = FpmRebuild::before($project);
        $this->pool($host, '8.4', "pm = dynamic\npm.max_children = 5\n");
        $rebuild?->apply();

        $this->assertSame(['test 8.4', 'running 8.4', 'restart 8.4'], $host->handlerJournal());
    }

    /** The rebuild answered success while the site behind it had no PHP handler. */
    public function test_a_served_version_that_runs_no_master_after_the_rebuild_fails_it(): void
    {
        [$host, $project] = $this->account(['8.4']);
        $this->pool($host, '8.4', "pm = dynamic\n");
        $host->running = ['8.4' => false];
        $host->restartStarts = false;

        $rebuild = FpmRebuild::before($project);
        try {
            $rebuild?->apply();
            $this->fail('A served version with no master must fail the rebuild.');
        } catch (\RuntimeException $e) {
            $this->assertSame('php-fpm8.4 is not running, so the sites on PHP 8.4 cannot be served.', $e->getMessage());
        }
    }

    /** The project reads as down with the reason until a rebuild finds the master running again. */
    public function test_a_master_that_does_not_run_is_recorded_on_the_project_and_cleared_once_it_does(): void
    {
        [$host, $project, $model] = $this->account(['8.4'], stored: true);
        $model->setDetails(['error' => null]);
        $this->pool($host, '8.4', "pm = dynamic\n");
        $host->running = ['8.4' => false];
        $host->restartStarts = false;

        try {
            FpmRebuild::before($project)?->apply();
        } catch (\RuntimeException) {
        }
        $message = 'php-fpm8.4 is not running, so the sites on PHP 8.4 cannot be served.';
        $this->assertSame($message, $model->getDetails()[FpmRebuild::DETAIL] ?? null);
        $this->assertSame($message, $model->getDetails()['error'] ?? null);

        $host->restartStarts = true;
        FpmRebuild::before($project)?->apply();

        $this->assertNull($model->getDetails()[FpmRebuild::DETAIL] ?? null);
        $this->assertNull($model->getDetails()['error'] ?? null);
    }

    public function test_clearing_the_record_keeps_an_error_something_else_wrote(): void
    {
        [$host, $project, $model] = $this->account(['8.4'], stored: true);
        $model->setDetails([FpmRebuild::DETAIL => 'php-fpm8.4 is not running, so the sites on PHP 8.4 cannot be served.', 'error' => 'Disk quota exceeded']);
        $this->pool($host, '8.4', "pm = dynamic\n");
        $host->running = ['8.4' => true];

        FpmRebuild::before($project)?->apply();

        $this->assertNull($model->getDetails()[FpmRebuild::DETAIL] ?? null);
        $this->assertSame('Disk quota exceeded', $model->getDetails()['error'] ?? null);
    }

    /** A version no domain uses runs no master: its pool is tested, and nothing is started for it. */
    public function test_a_version_no_domain_uses_is_tested_and_not_started(): void
    {
        [$host, $project] = $this->account(['8.4']);
        $this->pool($host, '8.3', "pm = dynamic\n");
        $this->pool($host, '8.4', "pm = dynamic\n");
        $host->running = ['8.4' => true, '8.3' => false];

        $rebuild = FpmRebuild::before($project);
        $this->pool($host, '8.3', "pm = static\n");
        $rebuild?->apply();

        $this->assertSame(['test 8.3', 'running 8.4'], $host->handlerJournal());
    }

    public function test_lsphp_reads_no_fpm_pool(): void
    {
        $this->setWebserver('openlitespeed');
        [, $project] = $this->account(['8.4']);

        $this->assertNull(FpmRebuild::before($project));
    }

    public function test_the_refusal_keeps_php_fpms_reasons_without_timestamps_and_its_closing_lines(): void
    {
        $this->assertSame('[pool www] pm.max_children must be a positive value', FpmStack::refusalOf(self::REFUSAL));
        $this->assertSame(
            '[pool www] pm.min_spare_servers(1) and pm.max_spare_servers(3) cannot be greater than pm.max_children(2)',
            FpmStack::refusalOf("[13-Dec-2026 22:30:26] ALERT: [pool www] pm.min_spare_servers(1) and pm.max_spare_servers(3) cannot be greater than pm.max_children(2)\n[13-Dec-2026 22:30:26] ERROR: FPM initialization failed\n")
        );
        $this->assertSame('php-fpm refuses its configuration.', FpmStack::refusalOf("[x] ERROR: FPM initialization failed\n"));
    }

    /**
     * @param  list<string>  $servedVersions
     * @return array{0: RebuildHost, 1: PhpHosting, 2: ModelsUser}
     */
    private function account(array $servedVersions, bool $stored = false): array
    {
        $host = new RebuildHost($this->root);
        $model = Mockery::mock(ModelsUser::class)->makePartial();
        $model->username = 'alice';
        $model->setDetails(['template' => 'default']);
        $domains = [];
        foreach ($servedVersions as $version) {
            $domain = Mockery::mock(Domain::class);
            $domain->shouldReceive('getPhpVersion')->andReturn($version);
            $domains[] = $domain;
        }
        $model->shouldReceive('getDomains')->andReturn($domains);
        $model->exists = $stored;
        $model->shouldReceive('save')->andReturn(true);
        $project = new PhpHosting(new ProjectAggregate($host, $model));
        $host->project = $project;

        return [$host, $project, $model];
    }

    private function pool(RebuildHost $host, string $version, string $contents): void
    {
        $dir = $host->projectDirPath('alice')."/php/{$version}/fpm/pool.d";
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir.'/www.conf', $contents);
    }

    private function readPool(RebuildHost $host, string $version): string
    {
        return (string) file_get_contents($host->projectDirPath('alice')."/php/{$version}/fpm/pool.d/www.conf");
    }

    private function setWebserver(?string $slug): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $slug);
    }
}

final class RebuildHost extends System
{
    /** @var array<string, bool> version => whether its master runs */
    public array $running = [];

    /** @var array<string, bool> version => whether php-fpm refuses its configuration */
    public array $refused = [];

    /** Whether a restart brings the master up. */
    public bool $restartStarts = true;

    public ?PhpHosting $project = null;

    /** @var list<string> */
    private array $journal = [];

    public function __construct(private string $root) {}

    public function engineDirPath(): string
    {
        return $this->root;
    }

    /** @return list<string> */
    public function handlerJournal(): array
    {
        return $this->journal;
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        foreach (['8.4', '8.3'] as $version) {
            if ($cmd === $this->inAccount(FpmStack::testConfigScript($version))) {
                $this->journal[] = "test {$version}";

                return ($this->refused[$version] ?? false) ? FakeProcess::of(FpmStack::EXIT_CONFIG_REFUSED, self::refusal()) : FakeProcess::ok();
            }
            if ($cmd === $this->inAccount(FpmStack::runningScript($version))) {
                $this->journal[] = "running {$version}";

                return ($this->running[$version] ?? false) ? FakeProcess::ok() : FakeProcess::failed("php-fpm{$version} did not start");
            }
            if ($cmd === $this->inAccount(FpmStack::reloadConfigScript($version))) {
                $this->journal[] = "reload {$version}";

                return FakeProcess::ok();
            }
            if ($this->project !== null && $cmd === $this->inAccount(FpmStack::restartScript($this->project->services(), $version))) {
                $this->journal[] = "restart {$version}";
                $this->running[$version] = $this->restartStarts;

                return $this->restartStarts ? FakeProcess::ok() : FakeProcess::failed("php-fpm{$version} did not start");
            }
        }

        return FakeProcess::forCommand($cmd);
    }

    private static function refusal(): string
    {
        return "[13-Dec-2026 22:30:26] ALERT: [pool www] pm.max_children must be a positive value\n"
            ."[13-Dec-2026 22:30:26] ERROR: failed to post process the configuration\n"
            ."[13-Dec-2026 22:30:26] ERROR: FPM initialization failed\n";
    }

    /** @return list<string> */
    private function inAccount(string $script): array
    {
        return Privileged::accountContainer('alice')->exec(['bash', '-c', $script]);
    }
}
