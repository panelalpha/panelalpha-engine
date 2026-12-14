<?php

namespace Tests\Unit\Integrations\Storage;

use App\Integrations\Storage\AbstractStorage;
use App\Integrations\Storage\Ftp;
use App\Integrations\Storage\S3;
use App\Integrations\Storage\StorageUnavailableException;
use Aws\Command;
use Aws\Exception\MultipartUploadException;
use Aws\Multipart\UploadState;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\DirectoryListing;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Ftp\UnableToConnectToFtpHost;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The FTP and S3 backup stores turn a driver's refusal into the engine's own errors, and a
 * file that is already gone into nothing at all.
 */
class RemoteStorageFailuresTest extends TestCase
{
    /** @return array<string, array{class-string<AbstractStorage>}> */
    public static function stores(): array
    {
        return ['ftp' => [Ftp::class], 's3' => [S3::class]];
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_a_refused_write_names_the_key_and_the_reason(string $store): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('writeStream')->willThrowException(UnableToWriteFile::atLocation('alice/1/a.bin', 'disk full'));

        try {
            (new $store($filesystem))->put('alice/1/a.bin', fopen('php://memory', 'r'));
            $this->fail('a refused write must raise');
        } catch (RuntimeException $e) {
            $this->assertSame('Could not write backup object: alice/1/a.bin: disk full.', $e->getMessage());
            $this->assertInstanceOf(UnableToWriteFile::class, $e->getPrevious());
        }
    }

    /** A full bucket is when the reason matters most; the SDK's own message wraps it in the request and its XML. */
    public function test_an_s3_write_the_store_refused_names_the_stores_reason(): void
    {
        $refused = $this->s3Refusal('PutObject', 'XMinioAdminBucketQuotaExceeded', 'Bucket quota exceeded');
        $filesystem = $this->filesystem();
        $filesystem->method('writeStream')->willThrowException(UnableToWriteFile::atLocation('alice/1/a.bin', $refused->getMessage(), $refused));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not write backup object: alice/1/a.bin: Bucket quota exceeded.');

        (new S3($filesystem))->put('alice/1/a.bin', fopen('php://memory', 'r'));
    }

    /** A large backup goes up in parts; the SDK lists each part's error in one message, with no previous exception. */
    public function test_an_s3_multipart_write_the_store_refused_names_the_stores_reason(): void
    {
        $parts = new MultipartUploadException(new UploadState([]), [1 => $this->s3Refusal('UploadPart', 'XMinioAdminBucketQuotaExceeded', 'Bucket quota exceeded')]);
        $filesystem = $this->filesystem();
        $filesystem->method('writeStream')->willThrowException(UnableToWriteFile::atLocation('alice/1/a.bin', $parts->getMessage(), $parts));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not write backup object: alice/1/a.bin: Bucket quota exceeded.');

        (new S3($filesystem))->put('alice/1/a.bin', fopen('php://memory', 'r'));
    }

    public function test_an_s3_write_that_could_not_connect_names_the_connection_error(): void
    {
        $unanswered = $this->unanswered();
        $filesystem = $this->filesystem();
        $filesystem->method('writeStream')->willThrowException(UnableToWriteFile::atLocation('alice/1/a.bin', $unanswered->getMessage(), $unanswered));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Could not write backup object: alice/1/a.bin: cURL error 7: Failed to connect to s3.example.test port 9000 after 0 ms: Connection refused.');

        (new S3($filesystem))->put('alice/1/a.bin', fopen('php://memory', 'r'));
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_an_unreadable_object_reads_as_not_found(string $store): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('readStream')->willThrowException(UnableToReadFile::fromLocation('alice/1/a.bin'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup object not found: alice/1/a.bin');

        (new $store($filesystem))->readStream('alice/1/a.bin');
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_a_size_the_driver_cannot_tell_reads_as_not_found(string $store): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('fileSize')->willThrowException(UnableToRetrieveMetadata::fileSize('alice/1/a.bin'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Backup object not found: alice/1/a.bin');

        (new $store($filesystem))->size('alice/1/a.bin');
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_a_store_that_cannot_say_whether_an_object_is_there_is_unavailable(string $store): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('fileExists')->willThrowException(UnableToCheckFileExistence::forLocation('alice/1/a.bin', $this->unanswered()));

        try {
            (new $store($filesystem))->exists('alice/1/a.bin');
            $this->fail('a store that did not answer must raise');
        } catch (StorageUnavailableException $e) {
            $this->assertSame('The backup storage could not be read for alice/1/a.bin: cURL error 7: Failed to connect to s3.example.test port 9000 after 0 ms: Connection refused.', $e->getMessage());
        }
    }

    public function test_an_s3_head_the_store_failed_is_unavailable_not_missing(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('fileSize')->willThrowException(UnableToRetrieveMetadata::fileSize('alice/1/a.bin', 'head failed', $this->s3Answer(503)));

        $this->expectException(StorageUnavailableException::class);

        (new S3($filesystem))->size('alice/1/a.bin');
    }

    public function test_an_s3_read_that_could_not_connect_is_unavailable_not_missing(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('readStream')->willThrowException(UnableToReadFile::fromLocation('alice/1/a.bin', 'get failed', $this->unanswered()));

        $this->expectException(StorageUnavailableException::class);

        (new S3($filesystem))->readStream('alice/1/a.bin');
    }

    public function test_an_s3_head_answered_404_is_still_not_found(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('fileSize')->willThrowException(UnableToRetrieveMetadata::fileSize('alice/1/a.bin', 'head failed', $this->s3Answer(404)));

        try {
            (new S3($filesystem))->size('alice/1/a.bin');
            $this->fail('a missing object must raise');
        } catch (RuntimeException $e) {
            $this->assertSame(RuntimeException::class, $e::class);
            $this->assertSame('Backup object not found: alice/1/a.bin', $e->getMessage());
        }
    }

    public function test_an_ftp_server_that_refuses_the_connection_is_unavailable_not_missing(): void
    {
        $filesystem = $this->filesystem();
        $filesystem->method('fileSize')->willThrowException(UnableToConnectToFtpHost::forHost('ftp.example.test', 21, false, 'Connection refused'));

        $this->expectException(StorageUnavailableException::class);
        $this->expectExceptionMessage('Unable to connect to host ftp.example.test at port 21. Connection refused.');

        (new Ftp($filesystem))->size('alice/1/a.bin');
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_deleting_an_object_that_cannot_be_deleted_is_quiet(string $store): void
    {
        $filesystem = $this->expecting();
        $filesystem->expects($this->once())->method('delete')->with('alice/1/a.bin')
            ->willThrowException(UnableToDeleteFile::atLocation('alice/1/a.bin'));

        (new $store($filesystem))->delete('/alice/1/a.bin');
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_an_empty_prefix_lists_nothing(string $store): void
    {
        $filesystem = $this->expecting();
        $filesystem->expects($this->never())->method('listContents');
        $filesystem->expects($this->never())->method('delete');

        (new $store($filesystem))->deletePrefix('/');
    }

    /** @param class-string<Ftp|S3> $store */
    #[DataProvider('stores')]
    public function test_an_empty_key_is_refused(string $store): void
    {
        $filesystem = $this->expecting();
        $filesystem->expects($this->never())->method('fileExists');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid key.');

        (new $store($filesystem))->exists('./');
    }

    public function test_an_s3_prefix_deletes_only_its_files(): void
    {
        $filesystem = $this->expecting();
        $filesystem->expects($this->once())->method('listContents')->with('alice/1', true)->willReturn(new DirectoryListing([
            new DirectoryAttributes('alice/1/logs'),
            new FileAttributes('alice/1/a.bin'),
            new FileAttributes('alice/1/logs/b.log'),
        ]));
        $deleted = [];
        $filesystem->method('delete')->willReturnCallback(function (string $path) use (&$deleted): void {
            $deleted[] = $path;
        });

        (new S3($filesystem))->deletePrefix('alice/1/');

        $this->assertSame(['alice/1/a.bin', 'alice/1/logs/b.log'], $deleted);
    }

    public function test_an_ftp_prefix_removes_its_files_then_every_directory_left_empty_deepest_first(): void
    {
        $filesystem = $this->filesystem();
        $removed = [];
        $filesystem->method('listContents')->willReturnCallback(
            fn (string $path, bool $deep): DirectoryListing => new DirectoryListing(match (true) {
                $deep => [
                    new DirectoryAttributes('alice/1/logs'),
                    new FileAttributes('alice/1/logs/b.log'),
                    new DirectoryAttributes('alice/1/logs/old'),
                ],
                $path === 'alice' => [new DirectoryAttributes('alice/2')],
                $path === 'alice/1/logs' => throw UnableToListContents::atLocation($path, false, new \RuntimeException('550')),
                default => [],
            })
        );
        $filesystem->method('delete')->willReturnCallback(function (string $path) use (&$removed): void {
            $removed[] = "file {$path}";
        });
        $filesystem->method('deleteDirectory')->willReturnCallback(function (string $path) use (&$removed): void {
            if ($path === 'alice/1/logs/old') {
                throw UnableToDeleteDirectory::atLocation($path, 'busy');
            }
            $removed[] = "dir {$path}";
        });

        (new Ftp($filesystem))->deletePrefix('alice/1');

        $this->assertSame(['file alice/1/logs/b.log', 'dir alice/1'], $removed);
    }

    /** What the SDK raises when the endpoint could not be reached: no response, so no status. */
    private function unanswered(): S3Exception
    {
        return new S3Exception(
            'Error executing "HeadObject" on "https://s3.example.test:9000/bucket/alice/1/a.bin"; AWS HTTP error: cURL error 7: Failed to connect to s3.example.test port 9000 after 0 ms: Connection refused (see https://curl.haxx.se/libcurl/c/libcurl-errors.html)',
            new Command('HeadObject'),
        );
    }

    /** What the SDK raises for an error document the store answered: its message names the request, then the code and the reason. */
    private function s3Refusal(string $command, string $code, string $message): S3Exception
    {
        return new S3Exception(
            "Error executing \"{$command}\" on \"https://s3.example.test:9000/bucket/alice/1/a.bin\"; AWS HTTP error:\n{$code} (client): {$message}",
            new Command($command),
            ['response' => new Response(403), 'code' => $code, 'type' => 'client', 'message' => $message],
        );
    }

    private function s3Answer(int $status): S3Exception
    {
        return new S3Exception("Error executing \"HeadObject\"; AWS HTTP error: {$status}", new Command('HeadObject'), ['response' => new Response($status)]);
    }

    private function filesystem(): FilesystemOperator&Stub
    {
        return $this->createStub(FilesystemOperator::class);
    }

    private function expecting(): FilesystemOperator&MockObject
    {
        return $this->createMock(FilesystemOperator::class);
    }
}
