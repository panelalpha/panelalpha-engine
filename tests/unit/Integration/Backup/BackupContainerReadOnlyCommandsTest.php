<?php

namespace Tests\Integration\Backup;

use App\Console\Commands\Backup\Container\EnsureDefaultCommand;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupSchedule;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/** The `pae` commands on a read-only backup store: they set and show the flag, and refuse what would write or delete. */
class BackupContainerReadOnlyCommandsTest extends TestCase
{
    use InMemoryDatabase;

    private const PERSISTED = '/opt/panelalpha/backups/attached';

    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->bootInMemoryDatabase();
        $this->root = sys_get_temp_dir().'/pa-read-only-cli-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/templates/starter', 0775, true);
        file_put_contents($this->root.'/templates/starter/manifest.json', '{}');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_create_makes_a_read_only_container_that_is_not_the_default(): void
    {
        $this->artisan('backup:container:create --no-interaction --force --name=panel-a --driver=local --location=/opt/panelalpha/backups/panel-a --read-only')
            ->expectsOutputToContain('Read-only: yes')
            ->doesntExpectOutputToContain('It is the default backup container.')
            ->assertExitCode(0);

        $container = BackupContainer::query()->where('name', 'panel-a')->sole();
        $this->assertTrue($container->read_only);
        $this->assertFalse($container->is_default);
    }

    public function test_create_makes_a_writable_container_without_the_option(): void
    {
        $this->artisan('backup:container:create --no-interaction --force --name=box --driver=local --location=/opt/panelalpha/backups/box')
            ->expectsOutputToContain('Read-only: no')
            ->assertExitCode(0);

        $this->assertFalse(BackupContainer::query()->where('name', 'box')->sole()->read_only);
    }

    public function test_update_turns_read_only_on_and_off(): void
    {
        $container = $this->container(readOnly: false, location: self::PERSISTED);

        $this->artisan('backup:container:update --no-interaction --force attached --read-only')->expectsOutputToContain('Read-only: yes')->assertExitCode(0);
        $this->assertTrue($container->fresh()->read_only);

        $this->artisan('backup:container:update --no-interaction --force attached --writable')->expectsOutputToContain('Read-only: no')->assertExitCode(0);
        $this->assertFalse($container->fresh()->read_only);

        $this->artisan('backup:container:update --no-interaction --force attached --read-only --writable')
            ->expectsOutputToContain('Pass --read-only or --writable, not both.')
            ->assertExitCode(1);
    }

    public function test_update_keeps_read_only_and_the_default_apart(): void
    {
        $container = $this->container(location: self::PERSISTED);
        $default = BackupContainer::create(['name' => 'local', 'driver' => 'local', 'location' => '/opt/panelalpha/backups/local', 'credentials' => null]);
        $default->makeDefault();

        $this->artisan('backup:container:update --no-interaction --force attached --default')
            ->expectsOutputToContain("Backup container 'attached' is read-only: it cannot be the default container.")
            ->assertExitCode(1);
        $this->artisan('backup:container:update --no-interaction --force local --read-only')
            ->expectsOutputToContain("Backup container 'local' is the default one")
            ->assertExitCode(1);

        $this->assertFalse($container->fresh()->is_default);
        $this->assertFalse($default->fresh()->read_only);

        $this->artisan('backup:container:update --no-interaction --force attached --default --writable')->assertExitCode(0);
        $this->assertTrue($container->fresh()->is_default);
    }

    public function test_show_and_list_say_which_container_is_read_only(): void
    {
        $this->container();

        $this->artisan('backup:container:show attached')->expectsOutputToContain('Read-only: yes')->assertExitCode(0);
        $this->artisan('backup:container:list')->expectsOutputToContain('Read-only')->assertExitCode(0);
    }

    public function test_the_test_command_lists_it_and_writes_nothing(): void
    {
        $this->container();
        $before = $this->tree();

        $this->artisan('backup:container:test attached')->expectsOutputToContain('Backup storage connection test succeeded.')->assertExitCode(0);

        $this->assertSame($before, $this->tree());
    }

    public function test_a_backup_into_it_is_refused_before_a_row_is_written(): void
    {
        $this->container();
        $this->makeUser('site', ['template' => 'default']);

        $this->artisan('project:backup:create site --container=attached')
            ->expectsOutputToContain("Backup container 'attached' is read-only: no backup of 'site' was taken into it.")
            ->assertExitCode(1);

        $this->assertSame(0, BackupRecord::query()->count());
    }

    public function test_a_schedule_into_it_is_refused(): void
    {
        $this->container();
        $this->makeUser('site', ['template' => 'default']);

        $this->artisan('project:backup:schedule site --container=attached --cron="0 3 * * *"')
            ->expectsOutputToContain("Backup container 'attached' is read-only: no automatic backup of 'site' can be taken into it.")
            ->assertExitCode(1);

        $this->assertSame(0, BackupSchedule::query()->count());
    }

    public function test_a_project_backup_in_it_is_not_deleted(): void
    {
        $container = $this->container();
        $backup = BackupRecord::prepare($this->makeUser('site', ['template' => 'default']), $container, 'api');
        $backup->saveBackupStatus('completed');

        $this->artisan("project:backup:delete site {$backup->id} --force")
            ->expectsOutputToContain("Backup container 'attached' is read-only: backup {$backup->id} was not deleted.")
            ->assertExitCode(1);

        $this->assertNotNull(BackupRecord::query()->find($backup->id));
    }

    public function test_a_template_in_it_is_neither_written_nor_deleted(): void
    {
        $this->container();
        $this->makeUser('site', ['template' => 'default']);
        $before = $this->tree();

        $this->artisan('backup:template:create site shop --container=attached')
            ->expectsOutputToContain("Backup container 'attached' is read-only: template 'shop' was not written.")
            ->assertExitCode(1);
        $this->artisan('backup:template:delete starter --container=attached --force')
            ->expectsOutputToContain("Backup container 'attached' is read-only: template 'starter' was not deleted.")
            ->assertExitCode(1);

        $this->assertSame($before, $this->tree());
    }

    public function test_a_container_that_holds_backups_is_not_deleted_and_an_empty_one_leaves_its_folder(): void
    {
        $container = $this->container();
        $backup = BackupRecord::prepare($this->makeUser('site', ['template' => 'default']), $container, 'api');
        $before = $this->tree();

        $this->artisan('backup:container:delete attached --delete-backups --force')
            ->expectsOutputToContain('the 1 backup it holds cannot be deleted with it')
            ->assertExitCode(1);
        $this->assertNotNull($container->fresh());

        $backup->delete();
        $this->artisan('backup:container:delete attached --force')->assertExitCode(0);

        $this->assertNull($container->fresh());
        $this->assertSame($before, $this->tree());
    }

    public function test_a_host_whose_only_container_is_read_only_still_gets_the_local_default(): void
    {
        $this->container();

        $this->artisan('backup:container:ensure-default')->expectsOutputToContain('Default backup container created')->assertExitCode(0);

        $this->assertSame(EnsureDefaultCommand::NAME, BackupContainer::defaultContainer()?->name);
    }

    public function test_a_read_only_container_named_local_keeps_the_host_without_a_default(): void
    {
        BackupContainer::create(['name' => EnsureDefaultCommand::NAME, 'driver' => 'local', 'location' => $this->root, 'credentials' => null, 'read_only' => true]);

        $this->artisan('backup:container:ensure-default')->expectsOutputToContain('is read-only and no other one can be written into; nothing created.')->assertExitCode(0);

        $this->assertNull(BackupContainer::defaultContainer());
        $this->assertSame(1, BackupContainer::query()->count());
    }

    /** An update refuses a local location the engine does not persist, so the commands that update name one it does. */
    private function container(bool $readOnly = true, ?string $location = null): BackupContainer
    {
        return BackupContainer::create(['name' => 'attached', 'driver' => 'local', 'location' => $location ?? $this->root, 'credentials' => null, 'read_only' => $readOnly]);
    }

    /** @return list<string> every folder and file below the store, a file with its size and content hash */
    private function tree(): array
    {
        $entries = [];
        $below = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($below as $entry) {
            $path = substr($entry->getPathname(), strlen($this->root) + 1);
            $entries[] = $entry->isDir() ? "d {$path}" : "f {$path} {$entry->getSize()} ".hash_file('sha256', $entry->getPathname());
        }
        sort($entries);

        return $entries;
    }
}
