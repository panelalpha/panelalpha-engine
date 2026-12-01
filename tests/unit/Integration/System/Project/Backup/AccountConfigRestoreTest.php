<?php

namespace Tests\Integration\System\Project\Backup;

use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\BackupItem;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\Backup\AccountConfigRestore;
use App\System\Project\Backup\StagingDirectory;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\HostCommand;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/** A container's ~/.panelalpha reaches a new project from the backup, or from the account the backup was taken of. */
class AccountConfigRestoreTest extends TestCase
{
    use InMemoryDatabase;

    private const string ARCHIVE = 'the-archived-directory';

    /** @var list<list<string>> */
    public array $ran = [];

    /** @var list<string> */
    public array $existing = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    }

    public function test_the_backups_directory_is_unpacked_and_moved_into_the_new_account(): void
    {
        [$record, $storage] = $this->backupOfAlice(['files', 'config', 'manifest']);
        $checked = [];
        $check = static function (BackupItem $item, string $path) use (&$checked): void {
            $checked[] = [$item->remote_path, (string) file_get_contents($path)];
        };

        $restored = (new AccountConfigRestore($this->project('bob'), $record, $check))->restore($storage);

        $this->assertTrue($restored);
        $this->assertSame(["readStream:alice/{$record->id}/config"], $storage->calls, 'only the account config is downloaded');
        $this->assertSame([["alice/{$record->id}/config", self::ARCHIVE]], $checked);
        $staged = StagingDirectory::root().'/bob/account-config/config';
        $this->assertContains($staged, $this->only('tar')[0], 'root unpacks the staged archive');
        $this->assertSame(['/home/bob/.panelalpha.incoming', '/home/bob/.panelalpha'], array_slice($this->only('mv')[array_key_last($this->only('mv'))], -2));
        $this->assertContains(['chmod', '--', '700', '/home/bob/.panelalpha'], $this->ran);
        $this->assertFileDoesNotExist($staged, 'the staging directory is cleaned');
    }

    /** The account a provision made may hold a directory already: it gives way to the backup's. */
    public function test_a_directory_the_new_account_already_holds_gives_way(): void
    {
        [$record, $storage] = $this->backupOfAlice(['files', 'config', 'manifest']);
        $this->existing = ['/home/bob/.panelalpha'];

        (new AccountConfigRestore($this->project('bob'), $record))->restore($storage);

        $moves = array_map(static fn (array $argv): array => array_slice($argv, -2), $this->only('mv'));
        $this->assertContains(['/home/bob/.panelalpha', '/home/bob/.panelalpha.pre-restore'], $moves);
        $this->assertContains(['rm', '-rf', '--', '/home/bob/.panelalpha.pre-restore'], $this->ran, 'and is not kept');
    }

    public function test_a_backup_without_the_item_restores_nothing(): void
    {
        [$record, $storage] = $this->backupOfAlice(['files', 'manifest']);

        $this->assertFalse((new AccountConfigRestore($this->project('bob'), $record))->restore($storage));
        $this->assertSame([], $storage->calls);
        $this->assertSame([], $this->ran);
    }

    public function test_an_archive_the_check_refuses_is_never_unpacked(): void
    {
        [$record, $storage] = $this->backupOfAlice(['config']);
        $refuse = static function (): void {
            throw new \InvalidArgumentException('The archive holds a link out of the account.');
        };

        try {
            (new AccountConfigRestore($this->project('bob'), $record, $refuse))->restore($storage);
            $this->fail('a refused archive must stop the restore');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('The archive holds a link out of the account.', $e->getMessage());
        }

        $this->assertSame([], $this->only('tar'));
        $this->assertSame([], $this->only('mv'));
    }

    public function test_an_archive_that_is_not_the_one_backed_up_is_never_unpacked(): void
    {
        [$record, $storage] = $this->backupOfAlice(['config']);
        $storage->readStreamOverrides["alice/{$record->id}/config"] = 'something-else';

        try {
            (new AccountConfigRestore($this->project('bob'), $record))->restore($storage);
            $this->fail('a checksum mismatch must stop the restore');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsStringIgnoringCase('checksum', $e->getMessage());
        }

        $this->assertSame([], $this->only('tar'));
    }

    public function test_the_source_accounts_directory_is_copied_without_what_an_archive_leaves_out(): void
    {
        $this->existing = ['/home/alice/.panelalpha'];

        $this->project('bob')->copyAccountConfigFrom($this->project('alice'));

        $this->assertSame([
            ['mkdir', '-m', '700', '--', '/home/bob/.panelalpha'],
            [
                'rsync', '-a', '--delete',
                '--exclude=/archives', '--exclude=/archive-extract-*', '--exclude=/cron', '--exclude=/cloudflared.env',
                '--', '/home/alice/.panelalpha/', '/home/bob/.panelalpha/',
            ],
            ['chmod', '--', '700', '/home/bob/.panelalpha'],
        ], $this->ran);
    }

    public function test_a_source_account_without_the_directory_gives_none(): void
    {
        $this->project('bob')->copyAccountConfigFrom($this->project('alice'));

        $this->assertSame([], $this->ran);
    }

    /** @return list<list<string>> the commands root ran with $binary */
    private function only(string $binary): array
    {
        return array_values(array_filter($this->ran, static fn (array $argv): bool => ($argv[0] ?? null) === $binary));
    }

    /** @return array{0: BackupRecord, 1: FakeStorage} a backup holding one item of each of $types */
    private function backupOfAlice(array $types): array
    {
        $container = BackupContainer::query()->create(['name' => 'disk', 'driver' => 'local', 'location' => '/tmp/backups', 'credentials' => null]);
        $record = BackupRecord::prepare($this->project('alice')->model(), $container, 'api');
        $record->setBackupStatus('completed');
        $record->save();
        $storage = new FakeStorage;
        foreach ($types as $type) {
            $key = "alice/{$record->id}/{$type}";
            $storage->objects[$key] = self::ARCHIVE;
            BackupItem::query()->create([
                'backup_id' => $record->id,
                'remote_path' => $key,
                'size_bytes' => strlen(self::ARCHIVE),
                'details' => ['type' => $type, 'name' => $type, 'sha256' => hash('sha256', self::ARCHIVE)],
            ]);
        }

        return [$record->fresh(['container', 'items']) ?? $record, $storage];
    }

    private function project(string $username): Project
    {
        $user = User::findByUsername($username)
            ?? $this->makeUser($username, ['template' => 'dind', 'mysql_prefix' => $username.'_', 'UID' => 1301, 'GID' => 1302]);

        return new Project($this->system(), $user);
    }

    private function system(): System
    {
        return new class($this) extends System
        {
            public function __construct(private readonly AccountConfigRestoreTest $test) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->ran[] = (array) HostCommand::argv($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $path = is_array($cmd) ? (string) (LocalRoot::values($cmd)[0] ?? '') : '';

                return in_array($path, $this->test->existing, true) ? FakeProcess::ok() : FakeProcess::failed('', 1);
            }
        };
    }
}
