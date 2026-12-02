<?php

namespace Tests\Unit\Integrations\Storage;

use App\Exceptions\BackupContainerReadOnlyException;
use App\Integrations\Storage\Ftp;
use App\Integrations\Storage\Local;
use App\Integrations\Storage\ReadOnlyStorage;
use App\Integrations\Storage\S3;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToListContents;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** A read-only store's storage reads as the store's own and changes nothing in it, whoever calls it. */
class ReadOnlyStorageTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/pa-read-only-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/site/1', 0775, true);
        file_put_contents($this->root.'/site/1/home.tar.gz', 'archive');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_put_is_refused_and_writes_nothing(): void
    {
        $before = $this->tree();
        $stream = fopen('php://memory', 'rb+');

        $refusal = $this->refusalOf(fn () => $this->storage()->put('site/2/home.tar.gz', $stream));

        $this->assertStringContainsString("Backup container 'attached' is read-only", $refusal->getMessage());
        $this->assertStringContainsString('site/2/home.tar.gz was not written', $refusal->getMessage());
        $this->assertSame('attached', $refusal->container);
        $this->assertSame(409, $refusal->getCode());
        $this->assertSame($before, $this->tree());
    }

    public function test_a_delete_is_refused_and_removes_nothing(): void
    {
        $before = $this->tree();

        $refusal = $this->refusalOf(fn () => $this->storage()->delete('site/1/home.tar.gz'));

        $this->assertStringContainsString('site/1/home.tar.gz was not deleted', $refusal->getMessage());
        $this->assertSame($before, $this->tree());
    }

    public function test_a_prefix_delete_is_refused_and_removes_nothing(): void
    {
        $before = $this->tree();

        $refusal = $this->refusalOf(fn () => $this->storage()->deletePrefix('site/1'));

        $this->assertStringContainsString('the objects under site/1 were not deleted', $refusal->getMessage());
        $this->assertSame($before, $this->tree());
    }

    public function test_it_reads_and_lists_as_the_store_does(): void
    {
        $storage = $this->storage();

        $this->assertTrue($storage->exists('site/1/home.tar.gz'));
        $this->assertFalse($storage->exists('site/1/missing.gz'));
        $this->assertSame(7, $storage->size('site/1/home.tar.gz'));
        $this->assertSame(['site/1/home.tar.gz' => 7], $storage->listFiles('site'));
        $this->assertSame('archive', stream_get_contents($storage->readStream('site/1/home.tar.gz')));
    }

    public function test_its_test_lists_a_local_store_and_leaves_it_as_it_is(): void
    {
        $before = $this->tree();

        $this->storage()->test();

        $this->assertSame($before, $this->tree());
    }

    public function test_its_test_fails_for_a_local_folder_that_does_not_exist_and_does_not_create_it(): void
    {
        $missing = $this->root.'/nowhere';
        $storage = new ReadOnlyStorage(new Local($missing), 'attached');

        try {
            $storage->test();
            $this->fail('A missing folder passed the test.');
        } catch (RuntimeException $e) {
            $this->assertSame("Backup storage root does not exist: {$missing}", $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($missing);
    }

    public function test_its_test_only_lists_a_remote_store(): void
    {
        foreach ([Ftp::class, S3::class] as $driver) {
            $filesystem = $this->createMock(FilesystemOperator::class);
            $filesystem->expects($this->once())->method('listContents')->with('', false)->willReturn(new DirectoryListing([]));
            $filesystem->method('directoryExists')->willReturn(true);
            $filesystem->expects($this->never())->method('write');
            $filesystem->expects($this->never())->method('writeStream');
            $filesystem->expects($this->never())->method('delete');

            (new ReadOnlyStorage(new $driver($filesystem), 'attached'))->test();
        }
    }

    public function test_its_test_answers_why_a_remote_store_cannot_be_listed(): void
    {
        $filesystem = $this->createStub(FilesystemOperator::class);
        $filesystem->method('listContents')->willThrowException(UnableToListContents::atLocation('', false, new RuntimeException('permission denied')));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup storage is not readable: ');

        (new ReadOnlyStorage(new Ftp($filesystem), 'attached'))->test();
    }

    private function storage(): ReadOnlyStorage
    {
        return new ReadOnlyStorage(new Local($this->root), 'attached');
    }

    private function refusalOf(callable $call): BackupContainerReadOnlyException
    {
        try {
            $call();
        } catch (BackupContainerReadOnlyException $e) {
            return $e;
        }

        $this->fail('The read-only storage did not refuse.');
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
