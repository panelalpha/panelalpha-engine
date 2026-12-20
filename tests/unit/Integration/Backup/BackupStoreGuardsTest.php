<?php

namespace Tests\Integration\Backup;

use App\Http\Middleware\Authenticate;
use App\Integrations\Storage\BackupStorage;
use App\Integrations\Storage\GuardedStorage;
use App\Integrations\Storage\S3;
use App\Integrations\Storage\StorageUnavailableException;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Http\OutboundUrl;
use App\Models\BackupContainer;
use Aws\S3\S3Client;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\InMemoryDatabase;
use Tests\Support\TestNetwork;
use Tests\TestCase;
use Throwable;

/**
 * What every caller of a remote store's storage gets, not only its connection test: the store's credentials masked in
 * the errors kept in backup rows and task history, a server no store can be refused before it is contacted, a prefix
 * that makes no key refused when the store is saved, and a short deadline on the reads an API request waits on.
 * Endpoints are names that never resolve (RFC 6761 `.invalid`), so no request leaves the test.
 */
class BackupStoreGuardsTest extends TestCase
{
    use InMemoryDatabase;

    private const SECRET = 'wJalrXUtnFEMI-K7MDENG';

    private const ACCESS_KEY = 'AKIAIOSFODNN7EXAMPLE';

    private const METADATA_NAME = 'metadata.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === self::METADATA_NAME ? [TestNetwork::METADATA] : []);
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        parent::tearDown();
    }

    /** The driver's own error names the endpoint, which here carries the secret, as a store's echoed error can. */
    public function test_a_store_error_that_holds_the_secret_reaches_no_caller_of_its_storage(): void
    {
        $container = $this->s3('http://store.invalid:1/'.self::SECRET);

        $message = $this->failureOf(fn () => $container->storage()->deletePrefix('alice/1'));

        $this->assertStringNotContainsString(self::SECRET, $message);
        $this->assertStringContainsString('http://store.invalid:1/***/my-bucket/', $message);
    }

    public function test_every_operation_masks_the_secret_and_the_access_key_id_and_keeps_the_kind_of_error(): void
    {
        $echo = 'AccessDenied: credential failed: '.self::SECRET.' for '.self::ACCESS_KEY;
        $failures = [
            'put' => new RuntimeException("Could not write backup object: alice/1/files.tar.gz: {$echo}"),
            'readStream' => new StorageUnavailableException("The backup storage could not be read for alice/1/manifest.json: {$echo}"),
            'delete' => new RuntimeException($echo),
            'deletePrefix' => new RuntimeException($echo),
            'listFiles' => new RuntimeException($echo),
            'exists' => new StorageUnavailableException($echo),
            'size' => new InvalidArgumentException($echo),
            'test' => new RuntimeException($echo),
        ];
        $container = $this->s3('http://store.invalid:1');

        foreach ($failures as $operation => $failure) {
            $storage = new GuardedStorage($this->failingStorage($failure), $container);
            try {
                match ($operation) {
                    'put' => $storage->put('alice/1/files.tar.gz', fopen('php://memory', 'rb')),
                    'readStream' => $storage->readStream('alice/1/manifest.json'),
                    'delete' => $storage->delete('alice/1/files.tar.gz'),
                    'deletePrefix' => $storage->deletePrefix('alice/1'),
                    'listFiles' => $storage->listFiles(''),
                    'exists' => $storage->exists('alice/1/manifest.json'),
                    'size' => $storage->size('alice/1/files.tar.gz'),
                    'test' => $storage->test(),
                };
                $this->fail("{$operation} did not fail");
            } catch (Throwable $e) {
                $this->assertStringNotContainsString(self::SECRET, $e->getMessage(), $operation);
                $this->assertStringNotContainsString(self::ACCESS_KEY, $e->getMessage(), $operation);
                $this->assertStringContainsString('credential failed: *** for ***', $e->getMessage(), $operation);
                $this->assertSame($failure::class, $e::class, $operation);
                $this->assertNull($e->getPrevious(), $operation);
            }
        }
    }

    public function test_an_error_without_a_secret_is_passed_on_as_it_is(): void
    {
        $failure = new StorageUnavailableException('The backup storage could not be read for alice/1/manifest.json: timed out.');
        $storage = new GuardedStorage($this->failingStorage($failure), $this->s3('http://store.invalid:1'));

        try {
            $storage->readStream('alice/1/manifest.json');
            $this->fail('the read did not fail');
        } catch (StorageUnavailableException $e) {
            $this->assertSame($failure, $e);
        }
    }

    /**
     * Only the connection test refused such a server: a listing sent its signed request there, and a backup kept the
     * page the core's own web server answered.
     */
    public function test_a_loopback_or_link_local_server_is_refused_by_every_operation_before_it_is_contacted(): void
    {
        $sftp = new BackupContainer;
        $sftp->driver = 'sftp';
        $sftp->location = '/backups';
        $sftp->credentials = ['host' => TestNetwork::LOOPBACK, 'port' => 1, 'username' => 'backup', 'password' => 'correct-horse-battery'];

        foreach ([$this->s3('http://'.TestNetwork::LOOPBACK.':1'), $this->s3('http://'.self::METADATA_NAME), $sftp] as $container) {
            $storage = $container->storage();
            $reads = [
                fn () => $storage->listFiles(''),
                fn () => $storage->readStream('alice/1/manifest.json'),
                fn () => $storage->exists('alice/1/manifest.json'),
                fn () => $storage->size('alice/1/manifest.json'),
            ];
            $writes = [
                fn () => $storage->put('alice/1/files.tar.gz', fopen('php://memory', 'rb')),
                fn () => $storage->delete('alice/1/files.tar.gz'),
                fn () => $storage->deletePrefix('alice/1'),
            ];

            foreach ($reads as $read) {
                $e = $this->exceptionOf($read);
                $this->assertInstanceOf(StorageUnavailableException::class, $e, $container->driver);
                $this->assertStringContainsString('a loopback, link-local, multicast, reserved or documentation address, which a backup store cannot be.', $e->getMessage());
            }
            foreach ($writes as $write) {
                $this->assertStringContainsString('which a backup store cannot be.', $this->failureOf($write));
            }
        }
    }

    public function test_a_store_listing_on_a_loopback_server_answers_the_refusal(): void
    {
        $container = BackupContainer::create(['name' => 'loop', 'driver' => 's3', 'location' => 'my-bucket', 'credentials' => [
            'access_key_id' => self::ACCESS_KEY,
            'secret_access_key' => self::SECRET,
            'endpoint' => 'http://'.TestNetwork::LOOPBACK.':1',
            'use_path_style_endpoint' => true,
        ]]);

        foreach (['stored-backups', 'templates'] as $listing) {
            $response = $this->getJson("/api/backup-containers/{$container->id}/{$listing}");

            $response->assertStatus(502);
            $this->assertStringContainsString('a loopback, link-local, multicast, reserved or documentation address', (string) $response->getContent(), $listing);
        }
    }

    /** Such a prefix passed the connection test, which writes at the bucket's top, then every listing and backup failed. */
    public function test_an_s3_prefix_that_makes_no_key_is_refused_on_create_and_update(): void
    {
        foreach (['../../escape', 'engines/../other', "p\0q", "line\nbreak", 'a\\..\\b'] as $prefix) {
            $this->postJson('/api/backup-containers', $this->s3Body('bucket', $prefix))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['credentials.prefix']);
        }
        $this->assertSame(0, BackupContainer::query()->count());

        $this->postJson('/api/backup-containers', $this->s3Body('bucket', 'engines/eu-1/'))->assertCreated();
        $box = BackupContainer::query()->where('name', 'bucket')->firstOrFail();

        $this->putJson("/api/backup-containers/{$box->id}", ['credentials' => $this->s3Body('bucket', '../escape')['credentials']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['credentials.prefix']);
        $this->assertSame('engines/eu-1/', $box->fresh()->credentials['prefix']);
    }

    /** A listing or a manifest read inside a request waited on the SDK's retries and an unbounded read. */
    public function test_reads_an_api_request_waits_on_have_a_short_deadline_and_a_backup_keeps_its_own(): void
    {
        $container = $this->s3('http://store.invalid:1');

        $bounded = (new StoredBackups)->withDeadline()->storage($container);
        $backup = (new StoredBackups)->storage($container);

        $this->assertSame(['connect_timeout' => S3::CONNECT_TIMEOUT_SECONDS, 'timeout' => S3::PROBE_TIMEOUT_SECONDS], $this->requestOptions($bounded));
        $this->assertSame(['connect_timeout' => S3::CONNECT_TIMEOUT_SECONDS], $this->requestOptions($backup));
        $this->assertSame(['connect_timeout' => S3::CONNECT_TIMEOUT_SECONDS, 'timeout' => S3::PROBE_TIMEOUT_SECONDS], $this->requestOptions($container->requestStorage()));
    }

    /** @return array<string, mixed> */
    private function s3Body(string $name, string $prefix): array
    {
        return ['name' => $name, 'driver' => 's3', 'location' => 'my-bucket', 'credentials' => [
            'access_key_id' => self::ACCESS_KEY,
            'secret_access_key' => self::SECRET,
            'endpoint' => 'https://s3.example.test',
            'prefix' => $prefix,
        ]];
    }

    /** @return array<string, mixed> the `http` options the store's S3 client gives every command */
    private function requestOptions(BackupStorage $storage): array
    {
        $this->assertInstanceOf(GuardedStorage::class, $storage);
        $this->assertInstanceOf(S3::class, $storage->storage);
        $read = static fn (object $object, string $property): mixed => (new \ReflectionProperty($object, $property))->getValue($object);
        /** @var S3Client $client */
        $client = $read($read($read($storage->storage, 'filesystem'), 'adapter'), 'client');
        $http = $client->getCommand('HeadBucket', ['Bucket' => 'my-bucket'])['@http'];

        return array_intersect_key(is_array($http) ? $http : [], ['connect_timeout' => true, 'timeout' => true]);
    }

    private function s3(string $endpoint): BackupContainer
    {
        $container = new BackupContainer;
        $container->name = 'bucket';
        $container->driver = 's3';
        $container->location = 'my-bucket';
        $container->credentials = [
            'access_key_id' => self::ACCESS_KEY,
            'secret_access_key' => self::SECRET,
            'region' => 'eu-west-1',
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
        ];

        return $container;
    }

    private function failingStorage(Throwable $failure): BackupStorage
    {
        return new class($failure) implements BackupStorage
        {
            public function __construct(private readonly Throwable $failure) {}

            public function put(string $key, $stream): void
            {
                throw $this->failure;
            }

            public function readStream(string $key)
            {
                throw $this->failure;
            }

            public function delete(string $key): void
            {
                throw $this->failure;
            }

            public function deletePrefix(string $prefix): void
            {
                throw $this->failure;
            }

            public function listFiles(string $prefix): array
            {
                throw $this->failure;
            }

            public function exists(string $key): bool
            {
                throw $this->failure;
            }

            public function size(string $key): int
            {
                throw $this->failure;
            }

            public function test(): void
            {
                throw $this->failure;
            }
        };
    }

    private function exceptionOf(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $e) {
            return $e;
        }

        $this->fail('the call did not fail');
    }

    private function failureOf(callable $call): string
    {
        return $this->exceptionOf($call)->getMessage();
    }
}
