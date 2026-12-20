<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\MysqlUser;
use App\Models\User;
use App\System;
use App\System\Filesystem;
use App\System\Project;
use App\System\Project\PhpHosting\WordPress\SiteDatabase;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A database restore leaves the MySQL user's password as it is, so a restored wp-config.php that holds the one the
 * user had when the backup was taken is given the user's current password again.
 */
class BackupRestoreSitePasswordTest extends TestCase
{
    use InMemoryDatabase;

    private string $engineDir;

    /** @var array{DB_NAME: ?string, DB_USER: ?string, DB_PASSWORD: ?string} wp-config.php as the site reads it now */
    public array $config = ['DB_NAME' => 'alice_app', 'DB_USER' => 'alice_app', 'DB_PASSWORD' => 'current'];

    /** @var array{DB_NAME: ?string, DB_USER: ?string, DB_PASSWORD: ?string} what the backup's wp-config.php holds */
    public array $restoredConfig = ['DB_NAME' => 'alice_app', 'DB_USER' => 'alice_app', 'DB_PASSWORD' => 'old'];

    /** @var list<string> */
    public array $passwordsSet = [];

    /** Whether the engine lists the site's MySQL user for the project. */
    private bool $siteUserListed = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->engineDir = sys_get_temp_dir().'/pa-restore-site-password-'.bin2hex(random_bytes(4));
        mkdir($this->engineDir.'/homes/alice', 0755, true);
        $this->app->instance(SiteDatabase::class, new class($this) extends SiteDatabase
        {
            public function __construct(private readonly BackupRestoreSitePasswordTest $test) {}

            public function nameOf(User $user): ?string
            {
                return $this->test->config['DB_NAME'];
            }

            public function userOf(User $user): ?string
            {
                return $this->test->config['DB_USER'];
            }

            public function passwordOf(User $user): ?string
            {
                return $this->test->config['DB_PASSWORD'];
            }

            public function usePassword(User $user, string $password): void
            {
                $this->test->passwordsSet[] = $password;
                $this->test->config['DB_PASSWORD'] = $password;
            }
        });
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->engineDir));
        parent::tearDown();
    }

    public function test_a_restored_wp_config_gets_the_password_the_site_connected_with_again(): void
    {
        $restore = $this->restore();

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertSame(['current'], $this->passwordsSet, 'the site was left on a password the MySQL user no longer has');
    }

    public function test_a_password_that_did_not_change_is_left_alone(): void
    {
        $this->restoredConfig['DB_PASSWORD'] = 'current';

        $this->restore();

        $this->assertSame([], $this->passwordsSet);
    }

    public function test_a_wp_config_naming_another_user_keeps_its_password(): void
    {
        $this->restoredConfig['DB_USER'] = 'alice_old';

        $this->restore();

        $this->assertSame([], $this->passwordsSet);
    }

    public function test_a_site_user_the_project_does_not_have_keeps_the_restored_password(): void
    {
        $this->siteUserListed = false;

        $this->restore();

        $this->assertSame([], $this->passwordsSet);
        $this->assertSame('old', $this->config['DB_PASSWORD']);
    }

    public function test_a_wp_config_that_cannot_be_written_fails_no_restore(): void
    {
        $this->app->instance(SiteDatabase::class, new class($this) extends SiteDatabase
        {
            public function __construct(private readonly BackupRestoreSitePasswordTest $test) {}

            public function nameOf(User $user): ?string
            {
                return $this->test->config['DB_NAME'];
            }

            public function userOf(User $user): ?string
            {
                return $this->test->config['DB_USER'];
            }

            public function passwordOf(User $user): ?string
            {
                return $this->test->config['DB_PASSWORD'];
            }

            public function usePassword(User $user, string $password): void
            {
                throw new \RuntimeException("wp config set DB_PASSWORD '{$password}' failed");
            }
        });

        $restore = $this->restore();

        $this->assertSame('completed', $restore->model()->fresh()->restoreStatus());
        $this->assertSame('old', $this->config['DB_PASSWORD']);
    }

    public function test_a_restore_of_the_databases_only_leaves_wp_config_alone(): void
    {
        $this->restore(['files' => false, 'volumes' => [], 'databases' => ['alice_app']]);

        $this->assertSame([], $this->passwordsSet);
    }

    /** @param  array<string, mixed>  $only */
    private function restore(array $only = []): BackupDouble
    {
        $user = $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1002], 'alice.test');
        if ($this->siteUserListed) {
            MysqlUser::query()->create(['user_id' => $user->id, 'user' => 'alice_app']);
        }
        $container = BackupContainer::query()->create(['name' => 'local', 'driver' => 'local', 'location' => '/tmp/backups']);
        $storage = new FakeStorage;
        $project = new Project($this->system(), $user);

        $created = new BackupDouble($project, BackupRecord::prepare($user, $container, 'artisan'), $storage);
        $created->dumpContents = "-- dump\nCREATE TABLE `wp_options` (\n";
        $created->run();

        $restore = new BackupDouble($project, $created->model()->fresh(['items']), $storage);
        $restore->databaseRows = ['alice_app'];
        $restore->onHomeRestored = function (): void {
            $this->config = $this->restoredConfig;
        };
        $restore->restore($only, [], true);

        return $restore;
    }

    private function system(): System
    {
        return new class($this->engineDir) extends System
        {
            public function __construct(private string $engineDir) {}

            public function engineDirPath(): string
            {
                return $this->engineDir;
            }

            public function homesDirPath(): string
            {
                return $this->engineDir.'/homes';
            }

            public function filesystem(): Filesystem
            {
                return new class($this) extends Filesystem
                {
                    public function assertFreeSpace(int $bytes): void {}
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(['true']);
                $process->run();

                return $process;
            }
        };
    }
}
