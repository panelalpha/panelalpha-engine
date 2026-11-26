<?php

namespace Tests\Integration\System;

use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Dind\CopyVolumes;
use App\System\Project\EmptyTarget;
use App\System\Projects;
use App\System\Services\Mysql;
use App\System\Services\Mysql\Databases;
use App\System\Services\Mysql\ImportAccount;
use App\System\Services\Mysql\Privileges;
use App\System\Services\Mysql\Users;
use PDO;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\KnowsEveryImportAccount;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * An empty PHP hosting project filled with a copy of another. The file commands run for real in a scratch directory;
 * only the database server, du, df and the account start are faked.
 */
class ProjectsFillTest extends TestCase
{
    use InMemoryDatabase;

    private string $root;

    private object $record;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-fill-'.bin2hex(random_bytes(6));
        $this->record = (object) [
            'failStart' => false,
            'createdDatabases' => [],
            'deletedDatabases' => [],
            'createdUsers' => [],
            'deletedUsers' => [],
            'copies' => [],
            'serverUsers' => [],
        ];
        $this->app->instance(EmptyTarget::class, new EmptyTarget(static fn (): bool => true));
        $this->writeDocroot('tpl', ['index.php' => 'template site', 'about.php' => 'about']);
        $this->writeDocroot('shop', ['index.html' => 'placeholder']);
        $this->projects();
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_the_empty_project_takes_the_files_and_new_databases_under_its_own_prefix(): void
    {
        $result = $this->fill();

        $this->assertSame('template site', file_get_contents($this->docroot('shop').'/index.php'));
        $this->assertFileExists($this->docroot('shop').'/about.php');
        $this->assertFileDoesNotExist($this->docroot('shop').'/index.html');
        $this->assertSame('template site', file_get_contents($this->docroot('tpl').'/index.php'));
        $this->assertSame(['tpl_wp' => 'shop_wp'], $result->databases);
        $this->assertSame(['tpl_wp' => 'shop_wp'], $result->users);
        $this->assertSame([['tpl_wp', 'shop_wp']], $this->record->copies);
        $shop = User::findByUsernameOrFail('shop');
        $this->assertSame(['shop_wp'], $shop->mysqlDatabases()->pluck('database')->all());
        $this->assertSame(['shop_wp'], $shop->mysqlUsers()->pluck('user')->all());
        $this->assertSame('/shop.example.test/public_html', $shop->getMainDomain()?->getDocumentRoot());
        $this->assertSame('success', $shop->getDeploymentStatus());
        $this->assertNoFillLeftovers();
    }

    public function test_the_project_keeps_its_own_settings(): void
    {
        $this->fill();

        $details = User::findByUsernameOrFail('shop')->getDetails();
        $this->assertSame('shop_', $details['mysql_prefix'] ?? null);
        $this->assertSame('2G', $details['memory_limit'] ?? null);
        $this->assertSame(['type' => 'project', 'from' => 'tpl'], $details['source'] ?? null);
    }

    public function test_without_databases_only_the_files_are_copied(): void
    {
        $result = $this->fill(copyDatabases: false);

        $this->assertSame([], $result->databases);
        $this->assertSame([], $this->record->createdDatabases);
        $this->assertSame('template site', file_get_contents($this->docroot('shop').'/index.php'));
    }

    public function test_a_failed_fill_puts_the_project_back_to_empty(): void
    {
        $this->record->failStart = true;

        $e = $this->fillFails('start exploded');

        $this->assertSame('placeholder', file_get_contents($this->docroot('shop').'/index.html'));
        $this->assertFileDoesNotExist($this->docroot('shop').'/index.php');
        $this->assertSame(['shop_wp'], $this->record->deletedDatabases);
        $this->assertSame(['shop_wp'], $this->record->deletedUsers);
        $shop = User::findByUsernameOrFail('shop');
        $this->assertSame([], $shop->mysqlDatabases()->pluck('database')->all());
        $this->assertSame([], $shop->mysqlUsers()->pluck('user')->all());
        $this->assertNull($shop->getDetails()['source'] ?? null);
        $this->assertSame($e->getMessage(), $shop->getDetails()['error'] ?? null);
        $this->assertNoFillLeftovers();
    }

    public function test_a_failed_fill_keeps_the_projects_own_databases(): void
    {
        User::findByUsernameOrFail('shop')->mysqlDatabases()->create(['database' => 'shop_own']);
        $this->record->failStart = true;

        $this->fillFails('start exploded');

        $this->assertSame(['shop_own'], User::findByUsernameOrFail('shop')->mysqlDatabases()->pluck('database')->all());
        $this->assertNotContains('shop_own', $this->record->deletedDatabases);
    }

    public function test_a_name_already_held_on_the_database_server_stops_the_fill_before_anything_is_made(): void
    {
        $this->record->serverUsers = ['shop_wp'];

        $this->fillFails("database user would be named 'shop_wp', which already exists");

        $this->assertSame([], $this->record->createdDatabases);
        $this->assertSame([], $this->record->createdUsers);
        $this->assertSame([], $this->record->deletedUsers);
        $this->assertSame([], $this->record->deletedDatabases);
        $this->assertSame('placeholder', file_get_contents($this->docroot('shop').'/index.html'));
        $this->assertNull(User::findByUsernameOrFail('shop')->getDetails()['source'] ?? null);
    }

    public function test_a_project_that_is_no_longer_empty_is_left_alone(): void
    {
        $this->app->instance(EmptyTarget::class, new EmptyTarget(static fn (): bool => false));

        $this->fillFails('already holds a site');

        $this->assertSame('placeholder', file_get_contents($this->docroot('shop').'/index.html'));
        $this->assertSame([], $this->record->createdDatabases);
    }

    private function fill(bool $copyDatabases = true): Mysql\DatabaseCopyResult
    {
        return (new Projects($this->system()))->fillFromProject('tpl', 'shop', $copyDatabases, static function (string $line): void {});
    }

    private function fillFails(string $message): \Throwable
    {
        try {
            $this->fill();
        } catch (\Throwable $e) {
            $this->assertStringContainsString($message, $e->getMessage());

            return $e;
        }

        $this->fail('the fill should have failed');
    }

    private function assertNoFillLeftovers(): void
    {
        $this->assertFileDoesNotExist($this->root.'/shop/.pre-push');
        $this->assertFileDoesNotExist($this->root.'/shop/.incoming');
        $this->assertFileDoesNotExist($this->root.'/rollbacks/shop');
    }

    private function projects(): void
    {
        $template = $this->makeUser('tpl', ['mysql_prefix' => 'tpl_', 'memory_limit' => '1G']);
        $template->status = 'suspended';
        $template->save();
        $this->makeMainDomain($template, 'tpl.example.test');
        $template->mysqlDatabases()->create(['database' => 'tpl_wp']);
        $template->mysqlUsers()->create(['user' => 'tpl_wp']);
        $shop = $this->makeUser('shop', [
            'mysql_prefix' => 'shop_',
            'memory_limit' => '2G',
            'source' => ['type' => 'project', 'from' => 'tpl'],
        ]);
        $this->makeMainDomain($shop, 'shop.example.test');
    }

    /** @param  array<string, string>  $files */
    private function writeDocroot(string $username, array $files): void
    {
        $docroot = $this->docroot($username);
        mkdir($docroot, 0777, true);
        foreach ($files as $name => $content) {
            file_put_contents($docroot.'/'.$name, $content);
        }
    }

    private function docroot(string $username): string
    {
        return "{$this->root}/{$username}/{$username}.example.test/public_html";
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

            public function project(User $model): Project
            {
                return new class($this->root.'/'.$model->username, $this->record) extends Project
                {
                    public function __construct(private string $home, private object $record) {}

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

                    public function fixPermissions(): void {}

                    public function handStagedHomeToAccount(string $stagedHome): void {}

                    public function start(): void
                    {
                        if ($this->record->failStart) {
                            $this->record->failStart = false;
                            throw new \RuntimeException('start exploded');
                        }
                    }
                };
            }

            public function mysql(): Mysql
            {
                return new FillMysql($this->record);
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

class FillMysql extends Mysql
{
    use KnowsEveryImportAccount;

    public function __construct(private object $record)
    {
        parent::__construct(null);
    }

    public function copyInSitesDb(string $from, string $to, ?string $table, ImportAccount $account, string $failurePrefix): void
    {
        $this->record->copies[] = [$from, $to];
    }

    public function databases(): Databases
    {
        return new class($this->record) extends Databases
        {
            public function __construct(private object $record)
            {
                parent::__construct(new PDO('sqlite::memory:'));
            }

            public function createDatabase(string $name): void
            {
                $this->record->createdDatabases[] = $name;
            }

            public function deleteDatabase(string $name): void
            {
                $this->record->deletedDatabases[] = $name;
            }

            public function databaseExists(string $name): bool
            {
                return in_array($name, $this->record->createdDatabases, true);
            }
        };
    }

    public function users(): Users
    {
        return new class($this->record) extends Users
        {
            public function __construct(private object $record)
            {
                parent::__construct(new PDO('sqlite::memory:'), '%');
            }

            public function createUser(string $name, string $password): void
            {
                $this->record->createdUsers[] = $name;
            }

            public function deleteUser(string $name): void
            {
                $this->record->deletedUsers[] = $name;
            }

            public function userExists(string $name): bool
            {
                return in_array($name, $this->record->serverUsers, true);
            }
        };
    }

    public function privileges(): Privileges
    {
        return new class extends Privileges
        {
            public function __construct()
            {
                parent::__construct(new PDO('sqlite::memory:'), '%');
            }

            public function showPrivileges(string $user): array
            {
                return $user === 'tpl_wp' ? ['tpl_wp' => 'ALL PRIVILEGES'] : [];
            }

            public function updatePrivileges(string $user, string $database, string $privileges): void {}

            public function revokeIfExists(string $user, string $database): void {}
        };
    }
}
