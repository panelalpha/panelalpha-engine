<?php

namespace Tests\Unit\Integrations\Storage;

use App\Integrations\Storage\Ftp;
use App\Integrations\Storage\ReadOnlyStorage;
use League\Flysystem\DirectoryListing;
use League\Flysystem\Ftp\UnableToConnectToFtpHost;
use League\Flysystem\Ftp\UnableToResolveConnectionRoot;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** An SFTP or FTP store's write test creates a missing location first; a read-only store's test creates nothing. */
class RemoteStorageRootTest extends TestCase
{
    private const PROBE = '.panelalpha-backup-probe';

    private const LOCATION = '/store/backups/engine-7-k2f9';

    /** @var list<string> */
    private array $calls = [];

    private bool $rootExists = false;

    public function test_sftp_creates_a_missing_root_before_the_probe(): void
    {
        (new Ftp($this->sftpStore()))->test();

        $this->assertSame(['root: mkdir ', 'root: write '.self::PROBE, 'root: delete '.self::PROBE], $this->calls);
        $this->assertTrue($this->rootExists);
    }

    public function test_sftp_passes_on_a_root_that_exists(): void
    {
        $this->rootExists = true;

        (new Ftp($this->sftpStore()))->test();

        $this->assertSame(['root: mkdir ', 'root: write '.self::PROBE, 'root: delete '.self::PROBE], $this->calls);
    }

    public function test_ftp_creates_a_missing_location_from_a_connection_outside_it(): void
    {
        (new Ftp($this->ftpStore(), $this->outsideStore(), self::LOCATION))->test();

        $this->assertSame(['outside: mkdir '.self::LOCATION, 'root: write '.self::PROBE, 'root: delete '.self::PROBE], $this->calls);
        $this->assertTrue($this->rootExists);
    }

    public function test_ftp_passes_on_a_location_that_exists(): void
    {
        $this->rootExists = true;

        (new Ftp($this->ftpStore(), $this->outsideStore(), self::LOCATION))->test();

        $this->assertSame(['outside: mkdir '.self::LOCATION, 'root: write '.self::PROBE, 'root: delete '.self::PROBE], $this->calls);
    }

    public function test_a_root_that_cannot_be_created_answers_not_writable_and_writes_nothing(): void
    {
        $outside = $this->createStub(FilesystemOperator::class);
        $outside->method('createDirectory')->willThrowException(UnableToCreateDirectory::atLocation(self::LOCATION, 'permission denied'));

        try {
            (new Ftp($this->ftpStore(), $outside, self::LOCATION))->test();
            $this->fail('A root that cannot be created passed the test.');
        } catch (RuntimeException $e) {
            $this->assertSame('Backup storage is not writable: permission denied', $e->getMessage());
        }

        $this->assertSame([], $this->calls);
    }

    public function test_a_server_that_cannot_be_reached_answers_not_writable_with_the_drivers_reason(): void
    {
        $outside = $this->createStub(FilesystemOperator::class);
        $outside->method('createDirectory')->willThrowException(UnableToConnectToFtpHost::forHost('ftp.example.com', 21, false));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup storage is not writable: Unable to connect to host ftp.example.com at port 21.');

        (new Ftp($this->ftpStore(), $outside, self::LOCATION))->test();
    }

    public function test_a_read_only_sftp_store_on_a_missing_root_is_refused_and_nothing_is_created(): void
    {
        $storage = new ReadOnlyStorage(new Ftp($this->sftpStore()), 'attached');

        try {
            $storage->test();
            $this->fail('A missing SFTP folder passed the read-only test.');
        } catch (RuntimeException $e) {
            $this->assertSame('Backup storage is not readable: the location does not exist', $e->getMessage());
        }

        $this->assertSame(['root: list ', 'root: exists '], $this->calls);
        $this->assertFalse($this->rootExists);
    }

    public function test_a_read_only_ftp_store_on_a_missing_root_is_refused_and_nothing_is_created(): void
    {
        $storage = new ReadOnlyStorage(new Ftp($this->ftpStore(), $this->outsideStore(), self::LOCATION), 'attached');

        try {
            $storage->test();
            $this->fail('A missing FTP folder passed the read-only test.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('Backup storage is not readable: ', $e->getMessage());
        }

        $this->assertSame([], $this->calls);
        $this->assertFalse($this->rootExists);
    }

    public function test_a_read_only_store_on_an_existing_root_passes_and_creates_nothing(): void
    {
        $this->rootExists = true;

        (new ReadOnlyStorage(new Ftp($this->sftpStore()), 'attached'))->test();
        (new ReadOnlyStorage(new Ftp($this->ftpStore(), $this->outsideStore(), self::LOCATION), 'attached'))->test();

        $this->assertSame(['root: list ', 'root: exists ', 'root: list ', 'root: exists '], $this->calls);
    }

    public function test_the_connection_outside_an_ftp_location_starts_where_the_location_is_read_from(): void
    {
        $this->assertSame('/', Ftp::ftpStartingDirectory('/store/backups'));
        $this->assertSame('', Ftp::ftpStartingDirectory('store/backups'));
    }

    /** Rooted in the location: a missing one lists as empty and refuses a write into it, as phpseclib's SFTP does. */
    private function sftpStore(): FilesystemOperator&Stub
    {
        $store = $this->rootedStore();
        $store->method('listContents')->willReturnCallback(fn (string $path): DirectoryListing => $this->listed($path));

        return $store;
    }

    /** Rooted in the location: a missing one cannot be opened at all, as Flysystem's FTP adapter does. */
    private function ftpStore(): FilesystemOperator&Stub
    {
        $store = $this->rootedStore();
        $store->method('listContents')->willReturnCallback(fn (string $path): DirectoryListing => $this->rootExists
            ? $this->listed($path)
            : throw UnableToResolveConnectionRoot::itDoesNotExist(self::LOCATION, 'No such file or directory'));

        return $store;
    }

    private function rootedStore(): FilesystemOperator&Stub
    {
        $store = $this->createStub(FilesystemOperator::class);
        $store->method('createDirectory')->willReturnCallback(fn (string $path) => $this->created('root', $path));
        $store->method('write')->willReturnCallback(fn (string $path) => $this->written($path));
        $store->method('delete')->willReturnCallback(fn (string $path) => $this->record('root', "delete {$path}"));
        $store->method('directoryExists')->willReturnCallback(fn (string $path): bool => $this->answerExists($path));

        return $store;
    }

    private function outsideStore(): FilesystemOperator&Stub
    {
        $store = $this->createStub(FilesystemOperator::class);
        $store->method('createDirectory')->willReturnCallback(fn (string $path) => $this->created('outside', $path));

        return $store;
    }

    private function listed(string $path): DirectoryListing
    {
        $this->record('root', "list {$path}");

        return new DirectoryListing([]);
    }

    private function created(string $store, string $path): void
    {
        $this->record($store, "mkdir {$path}");
        $this->rootExists = true;
    }

    private function written(string $path): void
    {
        if (! $this->rootExists) {
            throw UnableToWriteFile::atLocation($path, 'not able to write the file');
        }
        $this->record('root', "write {$path}");
    }

    private function answerExists(string $path): bool
    {
        $this->record('root', "exists {$path}");

        return $this->rootExists;
    }

    private function record(string $store, string $call): void
    {
        $this->calls[] = "{$store}: {$call}";
    }
}
