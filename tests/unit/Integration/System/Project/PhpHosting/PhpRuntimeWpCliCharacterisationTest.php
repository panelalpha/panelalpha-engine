<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Models\Domain;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\PhpRuntime;
use App\System\Project\PhpHosting\WordPress\MustUsePlugin;
use App\System\Project\PhpHosting\WordPress\WpCli;
use App\System\Services\Webserver;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * Pins the whole WP-CLI command line of a PHP-hosting account, and the refusal of a run with no exit code.
 */
class PhpRuntimeWpCliCharacterisationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->setWebserver('openlitespeed');
    }

    protected function tearDown(): void
    {
        $this->setWebserver(null);
        Mockery::close();
        parent::tearDown();
    }

    public function test_the_command_runs_the_matched_domains_php_as_the_account(): void
    {
        $host = new WpCliHost(FakeProcess::of(3, 'out', 'err'));
        $project = $this->project($host);

        $result = $project->phpRuntime()->runWpCli(['--path=/home/alice/shop.test/public_html', 'option', 'get', 'home']);

        $this->assertSame(['stdout' => 'out', 'stderr' => 'err', 'exit_code' => 3], $result);
        $this->assertCount(1, $host->commands);
        $this->assertTrue(LocalRoot::isRequest($host->commands[0]));
        $this->assertSame('account-container.exec', LocalRoot::action($host->commands[0]));
        $this->assertSame('1001:1002', LocalRoot::values($host->commands[0])[1]);
        $this->assertSame([
            // Stopped in the container, with tar or whatever else it started, before the engine stops waiting.
            'timeout', '-k', '10', (string) PhpRuntime::WP_CLI_SECONDS,
            '/usr/local/lsws/lsphp74/bin/php', '-d', 'memory_limit=768M', ...WpCli::PHP_FLAGS, '/opt/wp-cli.phar',
            '--exec='.MustUsePlugin::MEND_ON_LOAD,
            // shop.test is served over HTTPS, so the run is told so.
            '--exec='.MustUsePlugin::HTTPS_ON_LOAD.MustUsePlugin::WEBSERVER_CONTEXT_ON_LOAD,
            // WP-CLI's own deprecation notices stay out of the site's debug.log.
            '--exec='.WpCli::ownDeprecationsDropped('/opt/wp-cli.phar'),
            '--path=/home/alice/shop.test/public_html', 'option', 'get', 'home',
        ], LocalRoot::inAccount($host->commands[0]));
        $this->assertGreaterThan(PhpRuntime::WP_CLI_SECONDS, $host->timeouts[0], 'the engine waits longer than the run may take');
    }

    public function test_a_core_download_is_stopped_after_its_own_bound_and_says_so(): void
    {
        $host = new WpCliHost(FakeProcess::of(0), FakeProcess::of(124, "Downloading WordPress 6.8.3 (en_US)...\n", "Warning: PharData failed, falling back to 'tar xz' (copying contents failed)\n"));

        $result = $this->project($host)->phpRuntime()->runWpCli(['core', 'download', '--path=/home/alice/shop.test/public_html']);

        $this->assertCount(3, $host->commands, 'the room check, the download, then its leftovers removed');
        $this->assertSame(['timeout', '-k', '10', (string) PhpRuntime::DOWNLOAD_SECONDS], array_slice(LocalRoot::inAccount($host->commands[1]), 0, 4));
        $cleanup = LocalRoot::inAccount($host->commands[2]);
        $this->assertSame('1001:1002', LocalRoot::values($host->commands[2])[1], 'as the account: only its own files');
        $this->assertSame(['find', '/tmp', '-maxdepth', '1', '-user', '1001', '-newermt'], array_slice($cleanup, 0, 7));
        $this->assertSame(
            ['(', '-name', 'wp_*.tar.gz', '-o', '-name', 'wp-cli-extract-tarball-*', '-o', '(', '-name', 'php*', '-size', '+10M', ')', ')', '-exec', 'rm', '-rf', '{}', '+'],
            array_slice($cleanup, 8)
        );
        $this->assertSame(PhpRuntime::DOWNLOAD_SECONDS + 30, $host->timeouts[1]);
        $this->assertSame(124, $result['exit_code']);
        $this->assertSame("Warning: PharData failed, falling back to 'tar xz' (copying contents failed)\nWP-CLI did not finish within ".PhpRuntime::DOWNLOAD_SECONDS.' seconds and was stopped.', $result['stderr']);
    }

    public function test_a_core_download_without_room_within_the_disk_limit_fails_at_once_without_running(): void
    {
        $host = new WpCliHost(FakeProcess::of(1, '', 'fallocate: fallocate failed: Disk quota exceeded'));

        $result = $this->project($host)->phpRuntime()->runWpCli(['core', 'download', '--locale=pl_PL', '--path=/home/alice/shop.test/public_html']);

        $this->assertCount(1, $host->commands, 'WP-CLI never runs');
        $this->assertSame('account-container.exec', LocalRoot::action($host->commands[0]));
        $this->assertSame('1001:1002', LocalRoot::values($host->commands[0])[1], 'reserved as the account, so its disk limit counts');
        $this->assertSame(['/home/alice/shop.test', PhpRuntime::DOWNLOAD_ROOM_MB.'M'], array_slice(LocalRoot::inAccount($host->commands[0]), -2));
        $this->assertSame(1, $result['exit_code']);
        $this->assertSame(sprintf(PhpRuntime::NO_ROOM, PhpRuntime::DOWNLOAD_ROOM_MB, '/home/alice/shop.test/public_html'), $result['stderr']);
    }

    /** @return iterable<string, array{string, int}> */
    public static function roomChecks(): iterable
    {
        yield 'room' => ['', 2];
        yield 'a full disk' => ['fallocate: fallocate failed: No space left on device', 1];
        yield 'a filesystem that cannot reserve space' => ['fallocate: fallocate failed: Operation not supported', 2];
        yield 'a directory that is not there' => ['fallocate: cannot open /home/alice/new.test/.panelalpha-room-check.7: No such file or directory', 2];
    }

    #[DataProvider('roomChecks')]
    public function test_a_core_download_runs_unless_the_room_check_says_there_is_none(string $checkError, int $commands): void
    {
        $host = new WpCliHost(FakeProcess::of($checkError === '' ? 0 : 1, '', $checkError), FakeProcess::of(0, "Success: WordPress downloaded.\n"));

        $this->project($host)->phpRuntime()->runWpCli(['core', 'download', '--path=/home/alice/shop.test/public_html']);

        $this->assertCount($commands, $host->commands);
    }

    public function test_a_failed_core_download_removes_its_leftovers_and_a_finished_one_does_not(): void
    {
        $failed = new WpCliHost(FakeProcess::of(0), FakeProcess::of(1, '', "Error: Release not found.\n"), FakeProcess::of(0));
        $this->project($failed)->phpRuntime()->runWpCli(['core', 'download', '--version=0.1', '--path=/home/alice/shop.test/public_html']);
        $this->assertCount(3, $failed->commands);
        $this->assertSame('find', LocalRoot::inAccount($failed->commands[2])[0]);

        $finished = new WpCliHost(FakeProcess::of(0));
        $this->project($finished)->phpRuntime()->runWpCli(['core', 'download', '--path=/home/alice/shop.test/public_html']);
        $this->assertCount(2, $finished->commands);
    }

    public function test_only_core_download_is_checked_for_room(): void
    {
        $host = new WpCliHost(FakeProcess::of(0));

        $this->project($host)->phpRuntime()->runWpCli(['core', 'update', '--path=/home/alice/shop.test/public_html']);

        $this->assertCount(1, $host->commands);
        $this->assertSame(['timeout', '-k', '10', (string) PhpRuntime::WP_CLI_SECONDS], array_slice(LocalRoot::inAccount($host->commands[0]), 0, 4));
    }

    public function test_a_run_without_an_exit_code_is_refused(): void
    {
        $host = new WpCliHost(new class (['true']) extends Process {
            public function getExitCode(): ?int
            {
                return null;
            }
        });

        $this->expectExceptionMessage('Could not get exit code after running WP-CLI command: plugin list');

        $this->project($host)->phpRuntime()->runWpCli(['plugin', 'list']);
    }

    private function project(WpCliHost $host): PhpHosting
    {
        $shop = new Domain();
        $shop->domain = 'shop.test';
        $shop->setDetails(['php_version' => '7.4']);

        $model = Mockery::mock(ModelsUser::class)->makePartial();
        $model->username = 'alice';
        $model->setDetails(['UID' => 1001, 'GID' => 1002, 'memory_limit' => 1024]);
        $model->shouldReceive('findDomainByDocumentRoot')->with('/home/alice/shop.test/public_html')->andReturn($shop);
        $model->shouldReceive('findDomainByDocumentRoot')->andReturn(null);
        $model->shouldReceive('getMainDomain')->andReturn($shop);

        return new PhpHosting(new ProjectAggregate($host, $model));
    }

    private function setWebserver(?string $slug): void
    {
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, $slug);
    }
}

final class WpCliHost extends System
{
    /** @var list<string|list<string>> */
    public array $commands = [];

    /** @var list<int> */
    public array $timeouts = [];

    /** @var list<Process> */
    private array $answers;

    /** The last answer repeats. */
    public function __construct(Process ...$answers)
    {
        $this->answers = $answers;
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $this->commands[] = $cmd;
        $this->timeouts[] = $timeout;

        return count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
    }
}
