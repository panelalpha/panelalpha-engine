<?php

namespace Tests\Integration\Php;

use App\Exceptions\ProblemException;
use App\Lib\Domains\DomainPhpVersion;
use App\Lib\Domains\DomainSetLock;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A version switch stopped the old handler before it started the new one, and moved the webserver onto the new one
 * only after that: every request the old handler was serving was cut off, and new requests failed until the end.
 * The new handler now starts first, the webserver is moved onto it, and only then is the old one retired.
 */
class DomainPhpVersionSwitchTest extends TestCase
{
    private string $tmpRoot;

    /** @var System&object{journal: list<string>, startFails: bool} */
    private System $system;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/pa-php-switch-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/engine/templates/user/default/project/php', 0777, true);
        file_put_contents($this->tmpRoot . '/engine/templates/user/default/project/php/versions-available', "8.3\n8.2\n");

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        $users = require base_path('database/migrations/2014_10_12_000000_create_users_table.php');
        $domains = require base_path('database/migrations/2022_09_06_160855_create_domains_table.php');
        $users->up();
        $domains->up();

        $this->system = $this->fakeSystem($this->tmpRoot);
        $this->app->instance(System::class, $this->system);
        $this->setCurrentWebserver('nginx');
    }

    protected function tearDown(): void
    {
        $this->setCurrentWebserver(null);
        Schema::dropIfExists('domains');
        Schema::dropIfExists('users');
        (new Process(['rm', '-rf', $this->tmpRoot]))->run();
        parent::tearDown();
    }

    public function test_the_new_handler_starts_before_the_webserver_moves_and_the_old_one_is_retired_after(): void
    {
        $this->account();
        $domain = $this->domain('a.example', '8.3');

        (new DomainPhpVersion())->set($domain, '8.2');

        $this->assertSame([
            'write 8.2',
            'start 8.2',
            'account vhost 8.2',
            'host vhost 8.2',
            'host reload',
            'retire',
            'stop leftover 8.3',
        ], $this->system->journal);
        $this->assertSame('8.2', $this->storedVersion('a.example'));
        $this->assertLockFree();
    }

    /** A master of the old version that its service did not run outlives the retire, so it is stopped by name. */
    public function test_the_old_versions_handler_left_after_the_retire_is_stopped(): void
    {
        $this->account();
        $domain = $this->domain('a.example', '8.3');

        (new DomainPhpVersion())->set($domain, '8.2');

        $retire = array_search('retire', $this->system->journal, true);
        $this->assertNotFalse($retire);
        $this->assertSame('stop leftover 8.3', $this->system->journal[$retire + 1] ?? null, 'the old version is stopped once its service is retired');
    }

    public function test_a_version_another_domain_still_uses_is_not_stopped(): void
    {
        $this->account();
        $domain = $this->domain('a.example', '8.3');
        $this->domain('b.example', '8.3');

        (new DomainPhpVersion())->set($domain, '8.2');

        $this->assertContains('retire', $this->system->journal);
        $this->assertNotContains('stop leftover 8.3', $this->system->journal);
    }

    /** The old handler never stopped and the vhosts still point at it, so the site keeps being served. */
    public function test_a_new_handler_that_does_not_start_leaves_the_old_one_serving(): void
    {
        $this->account();
        $domain = $this->domain('a.example', '8.3');
        $this->system->startFails = true;

        $thrown = null;
        try {
            (new DomainPhpVersion())->set($domain, '8.2');
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'a handler that does not start fails the switch');
        $this->assertStringContainsString('did not start', $thrown->getMessage());

        $this->assertSame([
            'write 8.2',
            'start 8.2',
            'write 8.3',
            'retire',
        ], $this->system->journal, 'the old version is written back and what was started for the new one is stopped');
        $this->assertSame('8.3', $this->storedVersion('a.example'));
        $this->assertLockFree();
    }

    /**
     * A main domain rename replaced the row while the change waited: the change saved the old row and rebuilt its vhost
     * after the rename, answered 204, and the renamed domain kept its old version.
     */
    public function test_a_change_of_a_row_renamed_away_meanwhile_is_refused_and_writes_nothing(): void
    {
        $this->account();
        $domain = $this->domain('a.example', '8.3');
        Domain::query()->whereKey($domain->id)->delete();

        try {
            (new DomainPhpVersion())->set($domain, '8.2');
            $this->fail('The change was not refused.');
        } catch (ProblemException $e) {
            $this->assertSame(409, $e->status);
            $this->assertSame(DomainPhpVersion::DOMAIN_CHANGED, $e->problems[0]['code']);
        }

        $this->assertSame([], $this->system->journal);
        $this->assertLockFree();
    }

    /** It waits for a rename or delete of the project's domains, which take the same lock. */
    public function test_a_change_waits_for_another_change_of_the_projects_domains(): void
    {
        config(['limits.create_lock_wait_seconds' => 0]);
        $user = $this->account();
        $domain = $this->domain('a.example', '8.3');
        $running = Cache::lock(DomainSetLock::key($user), 30);
        $this->assertTrue($running->get());

        try {
            (new DomainPhpVersion())->set($domain, '8.2');
            $this->fail('The change did not wait.');
        } catch (ProblemException $e) {
            $this->assertSame(DomainSetLock::CODE, $e->problems[0]['code']);
        } finally {
            $running->release();
        }

        $this->assertSame([], $this->system->journal);
        $this->assertSame('8.3', $this->storedVersion('a.example'));
    }

    private function storedVersion(string $name): ?string
    {
        return Domain::query()->where('domain', $name)->firstOrFail()->getDetails()['php_version'] ?? null;
    }

    private function assertLockFree(): void
    {
        $user = User::findByUsername('alice');
        $this->assertNotNull($user);
        $lock = Cache::lock(DomainPhpVersion::lockKey($user), 1);
        $this->assertTrue($lock->get(), 'the switch lets go of its lock');
        $lock->release();
    }

    private function account(): User
    {
        $user = new User();
        $user->username = 'alice';
        $user->domain = 'alice.test';
        $user->password = 'secret';
        $user->setDetails(['template' => 'default', 'UID' => 1001, 'GID' => 1001]);
        $user->save();

        return $user;
    }

    private function domain(string $name, string $phpVersion): Domain
    {
        $user = User::findByUsername('alice');
        $this->assertNotNull($user);

        $domain = new Domain();
        $domain->user_id = $user->id;
        $domain->domain = $name;
        $domain->type = 'main';
        $domain->setDetails([
            'document_root' => "/{$name}/public_html",
            'aliases' => [],
            'php_version' => $phpVersion,
            'ssl_disabled' => true,
        ]);
        $domain->save();

        return Domain::query()->where('domain', $name)->firstOrFail();
    }

    private function setCurrentWebserver(?string $webserver): void
    {
        (new \ReflectionClass(Webserver::class))->getProperty('currentWebserver')->setValue(null, $webserver);
    }

    /**
     * Records, in order, what the switch does to the account's services and to the webserver; runs nothing.
     */
    private function fakeSystem(string $root): System
    {
        return new class ($root) extends System {
            /** @var list<string> */
            public array $journal = [];

            public bool $startFails = false;

            public function __construct(private string $root)
            {
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return false;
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
                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $process = new Process(['true']);
                $process->run();

                return $process;
            }

            public function project(User $model): Project
            {
                return new class ($this, $model) extends Project {
                    public function __construct(private System $recorder, User $model)
                    {
                        parent::__construct($recorder, $model);
                    }

                    public function syncPhpHandlersScripts(): void
                    {
                        $versions = array_map(static fn (Domain $domain): ?string => $domain->getPhpVersion(), $this->model()->getDomains());
                        $this->record('write ' . implode(',', $versions));
                    }

                    public function syncServices(): void
                    {
                        $this->record('sync');
                    }

                    public function startPhpHandler(string $phpVersion): void
                    {
                        $this->record("start {$phpVersion}");
                        if ($this->recorder->startFails) {
                            throw new \RuntimeException("The PHP {$phpVersion} handler of alice did not start.");
                        }
                    }

                    public function retireServices(): void
                    {
                        $this->record('retire');
                    }

                    public function stopLeftoverPhpHandler(string $phpVersion): void
                    {
                        $this->record("stop leftover {$phpVersion}");
                    }

                    public function rebuildDomain(Domain $domain): void
                    {
                        $this->record("account vhost {$domain->getPhpVersion()}");
                    }

                    private function record(string $step): void
                    {
                        $this->recorder->journal[] = $step;
                    }
                };
            }

            public function webserver(): Webserver
            {
                return new class ($this) extends Webserver {
                    public function __construct(private System $recorder)
                    {
                        parent::__construct($recorder);
                    }

                    public function rebuildDomainConfig(Domain $domain): void
                    {
                        $this->recorder->journal[] = "host vhost {$domain->getPhpVersion()}";
                    }

                    public function reload(bool $rebindIpListeners = false): void
                    {
                        $this->recorder->journal[] = 'host reload';
                    }
                };
            }
        };
    }
}
