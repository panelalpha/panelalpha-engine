<?php

namespace Tests\Integration\System;

use App\Lib\Deploy\Platform\Strategies;
use App\Models\Domain as DomainModel;
use App\Models\ProxyRule;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\Dind\HeldImage;
use App\System\Project\Domain;
use App\System\Project\EmptyTarget;
use App\System\Projects;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * An empty container project filled with a copy of another whose application does not start. The file commands run
 * for real in a scratch directory; the account's Docker, the route detection and the vhosts are recorded.
 */
class ProjectsContainerFillRollbackTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private object $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-fill-dind-'.bin2hex(random_bytes(6));
        $this->record = (object) ['events' => [], 'failStart' => true];
        $this->app->instance(EmptyTarget::class, new EmptyTarget(static fn (): bool => true));
        $this->app->instance(System::class, $this->system());
        $this->writeProject('src', ['index.js' => 'the application']);
        $this->writeProject('app', ['index.html' => 'welcome']);
        $this->containerProject('src', 3000, ['deploy_strategy' => Strategies::DOCKERFILE]);
        $this->containerProject('app', 8080, ['source' => ['type' => 'project', 'from' => 'src']]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_failed_fill_leaves_no_route_to_the_application(): void
    {
        $this->fillFails();

        $app = User::findByUsernameOrFail('app');
        $this->assertSame(0, ProxyRule::forUser('app')->count());
        $this->assertSame(8080, $app->getAppPort());
        $this->assertNull($app->getDeployStrategy());
        $this->assertNull($app->getDetails()['source'] ?? null);
        $this->assertSame('welcome', file_get_contents($this->root.'/app/project/index.html'));
        $this->assertFileDoesNotExist($this->root.'/app/project/index.js');
    }

    public function test_the_rollback_removes_the_copied_application_and_serves_the_domain_without_detecting_a_route(): void
    {
        $this->fillFails();

        $events = $this->record->events;
        $this->assertSame(['remove application app holding index.js'], array_values(preg_grep('/^remove application /', $events) ?: []));
        $this->assertCount(1, array_keys($events, 'detect route app', true));
        $rebuilds = array_keys($events, 'rebuild app.example.test with 0 routes', true);
        $this->assertCount(1, $rebuilds);
        $this->assertSame('reload webserver', $events[$rebuilds[0] + 1] ?? null);
        $this->assertContains('start account app', $events);
    }

    public function test_a_route_the_project_made_itself_is_kept(): void
    {
        ProxyRule::ensureGeneratedHttpPair('app', 'own.example.test', 8080);

        $this->fillFails();

        $this->assertSame(['own.example.test', 'own.example.test'], ProxyRule::forUser('app')->orderBy('id')->pluck('server_name')->all());
    }

    public function test_a_fill_that_fails_before_the_swap_removes_no_application(): void
    {
        symlink('/nowhere', $this->root.'/src/link');

        try {
            $this->fill();
            $this->fail('the fill should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('symbolic link', $e->getMessage());
        }

        $this->assertSame([], array_values(preg_grep('/^(remove application|detect route|rebuild) /', $this->record->events) ?: []));
        $this->assertSame(8080, User::findByUsernameOrFail('app')->getAppPort());
    }

    public function test_a_fill_that_starts_keeps_its_routes(): void
    {
        $this->record->failStart = false;

        $this->fill();

        $app = User::findByUsernameOrFail('app');
        $this->assertSame(2, ProxyRule::forUser('app')->count());
        $this->assertSame(3000, $app->getAppPort());
        $this->assertSame('the application', file_get_contents($this->root.'/app/project/index.js'));
        $this->assertSame([], array_values(preg_grep('/^remove application /', $this->record->events) ?: []));
    }

    private function fill(): void
    {
        (new Projects($this->system()))->fillFromProject('src', 'app', false, static function (string $line): void {});
    }

    private function fillFails(): void
    {
        try {
            $this->fill();
            $this->fail('the fill should have failed');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('the copy does not start', $e->getMessage());
            $this->assertStringNotContainsString('not fully put back', $e->getMessage());
        }
    }

    /** @param  array<string, mixed>  $details */
    private function containerProject(string $username, int $appPort, array $details): void
    {
        $project = $this->makeUser($username, ['template' => 'dind', 'app_port' => $appPort, 'UID' => 1001, 'GID' => 1001, ...$details]);
        $this->makeMainDomain($project, $username.'.example.test');
    }

    /** @param  array<string, string>  $files */
    private function writeProject(string $username, array $files): void
    {
        mkdir($this->root."/{$username}/project", 0777, true);
        foreach ($files as $name => $content) {
            file_put_contents($this->root."/{$username}/project/{$name}", $content);
        }
    }

    private function system(): System
    {
        return new class($this->record, $this->root) extends System
        {
            public function __construct(private object $record, private string $root) {}

            public function pushRollbacksDirPath(): string
            {
                return $this->root.'/rollbacks';
            }

            public function reloadWebserver(): bool
            {
                $this->record->events[] = 'reload webserver';

                return true;
            }

            public function project(User $model): Project
            {
                return new FilledContainerProject($this, $model, $this->root.'/'.$model->username, $this->record);
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                if (LocalRoot::isNative($argv)) {
                    return $this->finished(LocalRoot::argv($argv));
                }
                $argv = LocalRoot::plain($argv);

                return match ($argv[0]) {
                    'du' => $this->finished(['printf', "1\t%s\n", end($argv)]),
                    'df' => $this->finished(['printf', "Filesystem 1K-blocks Used Available Use%% Mounted\nfs 1 1 99999999 1%% /\n"]),
                    'rsync' => $this->finished(['cp', '-a', $argv[count($argv) - 2].'.', end($argv)]),
                    'chown', 'chmod' => $this->finished(['true']),
                    default => $this->finished($argv),
                };
            }

            /** @param  list<string>  $argv */
            private function finished(array $argv): Process
            {
                $process = new Process($argv);
                $process->run();

                return $process;
            }
        };
    }
}

/** A container project whose account Docker is recorded: it runs an application once its home holds one. */
class FilledContainerProject extends Project
{
    public function __construct(System $system, private User $project, private string $home, private object $record)
    {
        parent::__construct($system, $project);
    }

    public function homeDirPath(): string
    {
        return $this->home;
    }

    public function copyVolumesForClone(): ?CopyVolumes
    {
        return null;
    }

    public function hasUserApp(): bool
    {
        return is_file($this->home.'/project/index.js');
    }

    public function fixPermissions(): void {}

    public function handStagedHomeToAccount(string $stagedHome): void {}

    public function holdCopiedImage(string $path): ?HeldImage
    {
        return null;
    }

    public function provideCopiedImages(?string $path = null): void {}

    public function repointCopiedRunFile(User $source, ?string $path = null): void {}

    public function adoptCopiedEnvVars(User $source): void {}

    public function syncGeneratedProxyRules(): void
    {
        $this->record->events[] = 'detect route '.$this->project->username;
        ProxyRule::ensureGeneratedHttpPair($this->project->username, (string) $this->project->domain, (int) $this->project->getAppPort());
    }

    public function startUserApp(bool $forceRecreate = false): array
    {
        $this->record->events[] = 'start application '.$this->project->username;

        return $this->record->failStart
            ? ['stdout' => '', 'stderr' => 'the copy does not start', 'exit_code' => 1]
            : ['stdout' => '', 'stderr' => '', 'exit_code' => 0];
    }

    public function startedAppFailure(): ?string
    {
        return null;
    }

    public function abortRunningDeploy(bool $stopInnerDocker = true, bool $removeVolumes = false): void
    {
        $this->record->events[] = 'remove application '.$this->project->username.' holding '.implode(',', array_diff(scandir($this->home.'/project') ?: [], ['.', '..']));
    }

    public function start(): void
    {
        $this->record->events[] = 'start account '.$this->project->username;
    }

    public function domain(DomainModel $domainModel): Domain
    {
        return new class($this, $domainModel, $this->record) extends Domain
        {
            public function __construct(Project $project, private DomainModel $domain, private object $record)
            {
                parent::__construct($project, $domain);
            }

            public function rebuild(): void
            {
                $routes = ProxyRule::forUser($this->domain->getUser()->username)->count();
                $this->record->events[] = "rebuild {$this->domain->domain} with {$routes} routes";
            }
        };
    }
}
