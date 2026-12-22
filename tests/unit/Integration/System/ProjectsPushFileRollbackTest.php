<?php

namespace Tests\Integration\System;

use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Dind\CopyVolumes;
use App\System\Projects;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\ImportAccount;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Webserver;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\KnowsEveryImportAccount;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * A push that fails once the target's home has been swapped puts the previous
 * home back. The file commands run for real in a scratch directory; only the
 * database, du, df and the account start are faked.
 */
class ProjectsPushFileRollbackTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private object $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir() . '/pa-push-files-' . bin2hex(random_bytes(6));
        $this->record = (object) [
            'failStartTimes' => 0,
            'failCommand' => null,
            'restores' => [],
            'startedCommits' => [],
            'webserver' => null,
            'handedOver' => false,
        ];
        $this->writeHome('live', ['index.php' => 'live site', '.htaccess' => 'live rules']);
        $this->writeHome('stg', ['index.php' => 'staging site', 'new.php' => 'only on staging']);
        $this->stagingPair();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_failure_after_the_swap_puts_the_previous_home_back(): void
    {
        $this->record->failStartTimes = 1;

        $this->pushFails('start exploded');

        $this->assertLiveHomeIsUntouched();
        $this->assertSame([['live_wp', $this->root . '/rollbacks/live/live_wp.sql.gz']], $this->record->restores);
        $this->assertSame('start exploded', User::findByUsernameOrFail('live')->getDetails()['error'] ?? null);
    }

    public function test_the_next_push_succeeds_after_a_rolled_back_one(): void
    {
        $this->record->failStartTimes = 1;
        $this->pushFails('start exploded');

        $this->push();

        $this->assertSame('staging site', file_get_contents($this->docroot('live') . '/index.php'));
        $this->assertFileExists($this->docroot('live') . '/new.php');
        $this->assertNoPushLeftovers();
        $details = User::findByUsernameOrFail('live')->getDetails();
        $this->assertSame('stg-commit', $details['git_commit'] ?? null);
        $this->assertSame('Staging only', $details['deploy_label'] ?? null);
    }

    /** A LiteSpeed vhost names the file, so PHP answers nothing while the home is without it. */
    public function test_a_push_of_a_whole_home_without_the_php_prepend_keeps_the_targets(): void
    {
        rename($this->root . '/stg/stg.example.test', $this->root . '/stg/site');
        file_put_contents($this->live('.panelalpha-cookie-isolation.php'), 'the prepend');
        $this->record->failStartTimes = 1;
        $this->pushFails('start exploded');
        $this->assertStringEqualsFile($this->live('.panelalpha-cookie-isolation.php'), 'the prepend');

        $this->push();

        $this->assertStringEqualsFile($this->live('.panelalpha-cookie-isolation.php'), 'the prepend');
        $this->assertStringEqualsFile($this->live('site/public_html/index.php'), 'staging site');
        $this->assertNoPushLeftovers();
    }

    /** Handing the home over gives the file to the account, which could then edit it. */
    public function test_the_php_prepend_is_written_again_once_a_push_handed_the_home_to_the_account(): void
    {
        $prepend = $this->live('.panelalpha-cookie-isolation.php');
        file_put_contents($prepend, 'the prepend');
        $live = User::findByUsernameOrFail('live');
        $live->setDetails(['UID' => 1001, 'GID' => 1001]);
        $live->save();
        $webserver = $this->createStub(Webserver::class);
        $webserver->method('keepCookieIsolationPrepend')->willReturnCallback(function (User $user) use ($prepend): void {
            file_put_contents($prepend, $user->username . ($this->record->handedOver ? ' after' : ' before') . ' the hand-over');
        });
        $this->record->webserver = $webserver;

        $this->push();

        $this->assertStringEqualsFile($prepend, 'live after the hand-over');
    }

    public function test_a_failed_push_puts_the_targets_deploy_snapshot_back_before_starting_it_again(): void
    {
        $this->record->failStartTimes = 1;

        $this->pushFails('start exploded');

        $this->assertSame(['stg-commit', 'live-commit'], $this->record->startedCommits);
        $this->assertLiveKeepsItsDeploySnapshot();
    }

    public function test_a_push_refused_at_its_guards_keeps_the_targets_deploy_snapshot(): void
    {
        mkdir($this->live('.pre-push'));

        $this->pushFails('Incomplete previous push (.pre-push present)');

        $this->assertLiveKeepsItsDeploySnapshot();
    }

    public function test_a_failure_while_moving_the_home_aside_restores_it(): void
    {
        $this->record->failCommand = fn (array $argv): bool => $argv[0] === 'mv'
            && str_ends_with($argv[2], '/live.example.test')
            && str_ends_with($argv[3], '/.pre-push/');

        $this->pushFails("Failed to move 'live.example.test' aside before push swap");

        $this->assertLiveHomeIsUntouched();
    }

    public function test_a_failure_while_moving_the_incoming_in_restores_the_home(): void
    {
        $this->record->failCommand = fn (array $argv): bool => $argv[0] === 'mv'
            && str_contains($argv[2], '/.incoming/')
            && str_ends_with($argv[2], '/live.example.test');

        $this->pushFails("Failed to move incoming 'live.example.test' into target home");

        $this->assertLiveHomeIsUntouched();
    }

    public function test_a_failed_file_rollback_keeps_the_previous_home_and_says_where(): void
    {
        $this->record->failStartTimes = 1;
        $this->record->failCommand = fn (array $argv): bool => $argv[0] === 'mv'
            && str_contains($argv[2], '/.pre-push/');

        $e = $this->pushFails('start exploded');

        $this->assertStringContainsString(
            'restoring the files (the previous home is kept in ' . $this->live('.pre-push') . ')',
            $e->getMessage(),
        );
        $this->assertSame('live site', file_get_contents($this->live('.pre-push') . '/live.example.test/public_html/index.php'));

        $this->record->failCommand = null;
        $this->pushFails('Incomplete previous push (.pre-push present)');
    }

    public function test_a_failure_before_the_swap_leaves_the_home_alone(): void
    {
        $this->record->failCommand = fn (array $argv): bool => $argv[0] === 'rsync';

        $this->pushFails('Failed to rsync source home into .incoming');

        $this->assertLiveHomeIsUntouched();
    }

    private function assertLiveKeepsItsDeploySnapshot(): void
    {
        $details = User::findByUsernameOrFail('live')->getDetails();
        $this->assertSame('live-commit', $details['git_commit'] ?? null);
        $this->assertSame('main', $details['git_branch'] ?? null);
        $this->assertArrayNotHasKey('deploy_label', $details);
        $this->assertSame('live_', $details['mysql_prefix'] ?? null);
    }

    private function assertLiveHomeIsUntouched(): void
    {
        $this->assertSame('live site', file_get_contents($this->docroot('live') . '/index.php'));
        $this->assertSame('live rules', file_get_contents($this->docroot('live') . '/.htaccess'));
        $this->assertFileDoesNotExist($this->docroot('live') . '/new.php');
        $this->assertNoPushLeftovers();
    }

    private function assertNoPushLeftovers(): void
    {
        $this->assertFileDoesNotExist($this->live('.pre-push'));
        $this->assertFileDoesNotExist($this->live('.incoming'));
        $this->assertFileDoesNotExist($this->root . '/rollbacks/live');
    }

    private function push(): void
    {
        (new Projects($this->system()))->pushToApp('stg', 'live');
    }

    private function pushFails(string $message): \RuntimeException
    {
        try {
            $this->push();
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return $e;
        }

        $this->fail('the push should have failed');
    }

    private function stagingPair(): void
    {
        $live = $this->makeUser('live', ['mysql_prefix' => 'live_', 'git_commit' => 'live-commit', 'git_branch' => 'main']);
        $live->mysqlDatabases()->create(['database' => 'live_wp']);
        $live->mysqlUsers()->create(['user' => 'live_wp']);
        $stg = $this->makeUser('stg', [
            'mysql_prefix' => 'stg_',
            'git_commit' => 'stg-commit',
            'git_branch' => 'feature',
            'deploy_label' => 'Staging only',
        ]);
        $stg->mysqlDatabases()->create(['database' => 'stg_wp']);
        $stg->mysqlUsers()->create(['user' => 'stg_wp']);
        $stg->staging = $live->id;
        $stg->save();
    }

    /**
     * @param array<string, string> $files
     */
    private function writeHome(string $username, array $files): void
    {
        $docroot = $this->docroot($username);
        mkdir($docroot, 0777, true);
        foreach ($files as $name => $content) {
            file_put_contents($docroot . '/' . $name, $content);
        }
    }

    private function docroot(string $username): string
    {
        return "{$this->root}/{$username}/{$username}.example.test/public_html";
    }

    private function live(string $entry): string
    {
        return "{$this->root}/live/{$entry}";
    }

    private function system(): System
    {
        return new class ($this->record, $this->root) extends System {
            public function __construct(private object $record, private string $root)
            {
            }

            public function webserver(): Webserver
            {
                return $this->record->webserver ?? parent::webserver();
            }

            public function pushRollbacksDirPath(): string
            {
                return $this->root.'/rollbacks';
            }

            public function project(User $model): Project
            {
                return new class ($this, $this->root . '/' . $model->username, $this->record, $model) extends Project {
                    public function __construct(System $system, private string $home, private object $record, private User $user)
                    {
                        parent::__construct($system, $user);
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
                        return false;
                    }

                    public function fixPermissions(): void
                    {
                        if ($this->record->webserver !== null) {
                            parent::fixPermissions();
                        }
                    }

                    public function handStagedHomeToAccount(string $stagedHome): void
                    {
                    }

                    public function start(): void
                    {
                        $this->record->startedCommits[] = $this->user->getDetails()['git_commit'] ?? null;
                        if ($this->record->failStartTimes > 0) {
                            $this->record->failStartTimes--;
                            throw new \RuntimeException('start exploded');
                        }
                    }
                };
            }

            public function mysql(): Mysql
            {
                return new PushFileRollbackMysql($this->record);
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $argv = is_array($cmd) ? array_values($cmd) : [$cmd];
                if (LocalRoot::isNative($argv)) {
                    return $this->finished(LocalRoot::argv($argv));
                }
                $argv = LocalRoot::plain($argv);

                if ($this->record->failCommand !== null && ($this->record->failCommand)($argv)) {
                    return $this->finished(['false']);
                }

                return match ($argv[0]) {
                    'du' => $this->finished(['printf', "1\t%s\n", end($argv)]),
                    'df' => $this->finished(['printf', "Filesystem 1K-blocks Used Available Use%% Mounted\nfs 1 1 99999999 1%% /\n"]),
                    'rsync' => $this->finished(['cp', '-a', $argv[count($argv) - 2] . '.', end($argv)]),
                    'chown', 'chmod' => $this->finished(['true']),
                    'find' => $this->handedOver($argv),
                    default => $this->finished($argv),
                };
            }

            /**
             * @param list<string> $argv
             */
            private function handedOver(array $argv): Process
            {
                if (! in_array('chown', $argv, true)) {
                    return $this->finished($argv);
                }
                $this->record->handedOver = true;

                return $this->finished(['true']);
            }

            /**
             * @param list<string> $argv
             */
            private function finished(array $argv): Process
            {
                $process = new Process($argv);
                $process->run();

                return $process;
            }
        };
    }
}

class PushFileRollbackMysql extends Mysql
{
    use KnowsEveryImportAccount;

    public function __construct(private object $record)
    {
        parent::__construct(null);
    }

    public function dumpToGzip(string $name, string $dest, ?string $table = null): void
    {
        file_put_contents($dest, 'dump');
    }

    public function restoreFromGzip(User $owner, string $name, string $sqlGzPath): void
    {
        $this->record->restores[] = [$name, $sqlGzPath];
    }

    public function copyInSitesDb(string $from, string $to, ?string $table, ImportAccount $account, string $failurePrefix): void
    {
    }

    public function dropTableInSitesDb(User $owner, string $database, string $table): void
    {
    }

    public function databases(): Databases
    {
        return new class extends Databases {
            public function __construct()
            {
                parent::__construct(new PDO('sqlite::memory:'));
            }

            public function createDatabase(string $name): void
            {
            }

            public function deleteDatabase(string $name): void
            {
            }

            public function databaseExists(string $name): bool
            {
                return true;
            }
        };
    }

    public function privileges(): Privileges
    {
        return new class extends Privileges {
            public function __construct()
            {
                parent::__construct(new PDO('sqlite::memory:'), '%');
            }

            public function showPrivileges(string $user): array
            {
                return [];
            }

            public function updatePrivileges(string $user, string $database, string $privileges): void
            {
            }
        };
    }
}
