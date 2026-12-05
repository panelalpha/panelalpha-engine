<?php

namespace Tests\Integration\System\Project;

use App\Integrations\Statistics\Statistics;
use App\Lib\Deploy\DeployLog\StepWatchdog;
use App\Lib\HttpAcmeChallengeStore;
use App\Models\Domain as DomainModel;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Privileged;
use App\System\Project;
use App\System\Services\Webserver;
use App\System\Services\Webserver\WebserverInterface;
use PHPUnit\Framework\MockObject\Stub;
use Symfony\Component\Process\Process;
use Tests\Integration\Integrations\Statistics\FakeStatistics;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A name's HTTP-01 challenge files outlive neither the domain nor a previous owner: the next domain of that name serves
 * none of them, and the hourly prune sweeps a directory no domain has. The challenge files are on disk, and every
 * request about them is answered with the command the broker plans for it.
 */
class DomainAcmeChallengeLeftoversTest extends TestCase
{
    use InMemoryDatabase;

    private const DOMAIN = 'app.example.test';

    private const ON_DISK = [
        'acme.removeChallenges',
        'acme.removeStaleChallenges',
        'files.listAllNames',
        'files.deleteFilesTwoLevelsDownOlderThan',
    ];

    private string $root = '';

    /** @var list<list<string>|string> */
    public array $commands = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->app->instance(Statistics::class, new FakeStatistics);
        $this->root = sys_get_temp_dir().'/pa-acme-leftovers-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/engine/data/webserver/acme-challenges', 0777, true);
        mkdir($this->root.'/home/alice/public_html', 0777, true);
        putenv('PA_ROOT_LOCAL_ROOTS='.json_encode(['engine' => $this->root.'/engine']));
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_a_domain_created_over_a_previous_owners_challenge_serves_none_of_it(): void
    {
        $dir = $this->challenge(self::DOMAIN, 'previous_owner', 5);
        $system = $this->system($this->driver());

        $this->project($system)->domain($this->domainModel())->create();

        $this->assertDirectoryDoesNotExist($dir);
        $this->assertSame([], (new HttpAcmeChallengeStore($system))->listTokens(self::DOMAIN));
        $this->assertFalse((new HttpAcmeChallengeStore($system))->templateVars(self::DOMAIN)['http_acme_challenges_enabled']);
    }

    public function test_a_domain_delete_that_stops_at_the_web_server_keeps_none_of_its_challenges(): void
    {
        $dir = $this->challenge(self::DOMAIN, 'tok_1', 5);
        $driver = $this->driver();
        $driver->method('deleteDomainConfig')->willThrowException(new \RuntimeException('sites-http is down'));

        try {
            $this->project($this->system($driver))->domain($this->domainModel())->delete();
            $this->fail('Expected the delete to stop at the web server.');
        } catch (\RuntimeException $e) {
            $this->assertSame('sites-http is down', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($dir);
    }

    public function test_the_broker_is_given_the_domain_and_never_a_path(): void
    {
        $this->challenge(self::DOMAIN, 'tok_1', 5);

        $this->project($this->system($this->driver()))->domain($this->domainModel())->delete();

        $this->assertContains(Privileged::acmeChallenges()->removeChallenges(self::DOMAIN), $this->commands);
        foreach ($this->commands as $command) {
            if (str_starts_with((string) LocalRoot::action((array) $command), 'files.remove')) {
                $this->assertStringNotContainsString('acme-challenges', implode(' ', (array) $command));
            }
        }
    }

    public function test_the_prune_sweeps_a_stale_directory_no_domain_has_and_keeps_the_rest(): void
    {
        $this->makeMainDomain($this->makeUser('bob'), 'owned.example.test');
        $orphan = $this->challenge('deleted.example.test', 'tok_1', 120);
        $renaming = $this->challenge('renaming.example.test', 'tok_1', 1);
        $owned = $this->challenge('owned.example.test', 'tok_1', 120);
        $junk = $this->challenge('not_a_host', 'tok_1', 120);

        $rebuild = (new HttpAcmeChallengeStore($this->system($this->driver())))->prune();

        $this->assertSame([], $rebuild);
        $this->assertDirectoryDoesNotExist($orphan, 'a gone domain\'s token answers nobody, however young it is');
        $this->assertFileExists($renaming.'/tok_1', 'a directory written to within the hour may be an issuance in flight');
        $this->assertFileExists($owned.'/tok_1', 'a domain that exists keeps its token until the TTL');
        $this->assertFileExists($junk.'/tok_1', 'a name that is no hostname was never a domain\'s');
        $this->assertContains(
            Privileged::acmeChallenges()->removeStaleChallenges(HttpAcmeChallengeStore::ORPHAN_STALE_MINUTES, 'deleted.example.test', 'renaming.example.test'),
            $this->commands,
        );
    }

    /** A token, its file and directory last changed $minutesOld minutes ago. */
    private function challenge(string $domain, string $token, int $minutesOld): string
    {
        $dir = $this->root.'/engine/data/webserver/acme-challenges/'.$domain;
        mkdir($dir, 0777, true);
        file_put_contents($dir.'/'.$token, $token.'.thumbprint');
        $then = time() - $minutesOld * 60;
        touch($dir.'/'.$token, $then);
        touch($dir, $then);

        return $dir;
    }

    private function domainModel(): DomainModel
    {
        $domainModel = new DomainModel;
        $domainModel->domain = self::DOMAIN;
        $domainModel->details = ['ssl_disabled' => true, 'document_root' => '/public_html', 'aliases' => []];

        return $domainModel;
    }

    private function project(System $system): Project
    {
        $user = $this->createStub(ModelsUser::class);
        $user->method('__get')->willReturnCallback(static fn (string $key): mixed => $key === 'username' ? 'alice' : null);
        $user->method('getUid')->willReturn(1000);
        $user->method('getGid')->willReturn(1000);
        $user->method('linuxIds')->willReturn([1000, 1000]);
        $user->method('hasGitProject')->willReturn(false);
        $user->method('getTemplate')->willReturn('dind');

        return new Project($system, $user);
    }

    private function driver(): WebserverInterface&Stub
    {
        return $this->createStub(WebserverInterface::class);
    }

    /**
     * @param  list<string>|string  $cmd
     */
    public function answer(array|string $cmd): Process
    {
        $this->commands[] = $cmd;
        if (! is_array($cmd) || ! in_array(LocalRoot::action($cmd), self::ON_DISK, true)) {
            return FakeProcess::ok();
        }
        $process = new Process(LocalRoot::plain($cmd));
        $process->run();

        return $process;
    }

    private function system(WebserverInterface $driver): System
    {
        return new class($this, $this->root, $driver) extends System
        {
            public function __construct(
                private readonly DomainAcmeChallengeLeftoversTest $test,
                private readonly string $root,
                private readonly WebserverInterface $driver,
            ) {}

            public function engineDirPath(): string
            {
                return $this->root.'/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root.'/home';
            }

            public function projectHomeDirPath(string $username): string
            {
                return $this->root.'/home/'.$username;
            }

            public function directoryExists(string $path): bool
            {
                return is_dir($path);
            }

            public function webserver(): Webserver
            {
                $driver = $this->driver;

                return new class($driver) extends Webserver
                {
                    public function __construct(private readonly WebserverInterface $driver) {}

                    /** No shared PHP webserver behind the front. */
                    public function phpServerDriver(): ?WebserverInterface
                    {
                        return null;
                    }

                    public function driver(?string $slug = null): WebserverInterface
                    {
                        return $this->driver;
                    }

                    public function getCurrentWebserver(): string
                    {
                        return 'nginx-proxy';
                    }
                };
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return $this->test->answer($cmd);
            }

            public function runProcessWithCallbacks(string|array $cmd, array $env = [], int $timeout = 600, ?callable $onStart = null, ?callable $onOutput = null, ?StepWatchdog $watchdog = null): Process
            {
                return FakeProcess::failed('no process is started in this test');
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $process = $this->test->answer($cmd);
                if (! $process->isSuccessful()) {
                    throw new \RuntimeException('planned command failed: '.$process->getErrorOutput());
                }

                return $process->getOutput();
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function isDir(string $target): bool
                    {
                        return is_dir($target);
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }

                    public function makeDirFromTemplate(string $dir, string $templateDir, array $templateVars, ?string $chown = null, ?string $chmod = null, array $exclude = []): void
                    {
                        if (! is_dir($dir)) {
                            mkdir($dir, 0777, true);
                        }
                    }
                };
            }
        };
    }

    private function removeTree(string $path): void
    {
        if ($path === '' || ! is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
