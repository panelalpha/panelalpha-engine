<?php

namespace Tests\Integration\Backup;

use App\Integrations\Storage\S3;
use App\Lib\Backup\StorageProbe;
use App\Lib\Http\OutboundUrl;
use App\Models\BackupContainer;
use Aws\S3\S3Client;
use RuntimeException;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * A failing store test answers the storage's own reason, without the container's credentials. The endpoints are a
 * name that never resolves (RFC 6761 `.invalid`), so the driver fails at once; a loopback or link-local server is
 * refused before the driver is asked.
 */
class StorageProbeTest extends TestCase
{
    private const UNRESOLVABLE = 'store.invalid';

    /** Resolves to the metadata address for the guard only; the driver cannot resolve it. */
    private const METADATA_NAME = 'metadata.invalid';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        OutboundUrl::setResolverForTests(static fn (string $host): array => $host === self::METADATA_NAME ? [TestNetwork::METADATA] : []);
    }

    protected function tearDown(): void
    {
        OutboundUrl::setResolverForTests(null);
        parent::tearDown();
    }

    public function test_an_unreachable_endpoint_is_named_with_the_bucket_and_the_drivers_error(): void
    {
        $message = $this->failure($this->s3('http://'.self::UNRESOLVABLE.':1'));

        $this->assertStringStartsWith('s3 http://'.self::UNRESOLVABLE.':1 my-bucket: Backup storage is not writable: ', $message);
        $this->assertStringContainsString('http://'.self::UNRESOLVABLE.':1/my-bucket/', $message);
        $this->assertStringNotContainsString("\n", $message);
    }

    public function test_the_answer_masks_the_containers_credentials(): void
    {
        $message = $this->failure($this->s3('http://'.self::UNRESOLVABLE.':1/wJalrXUtnFEMI-K7MDENG'));

        $this->assertStringNotContainsString('wJalrXUtnFEMI-K7MDENG', $message);
        $this->assertStringStartsWith('s3 http://'.self::UNRESOLVABLE.':1/*** my-bucket: ', $message);
        $this->assertStringContainsString('http://'.self::UNRESOLVABLE.':1/***/my-bucket/', $message);
    }

    public function test_the_answer_masks_the_s3_access_key_id(): void
    {
        $message = $this->failure($this->s3('http://'.self::UNRESOLVABLE.':1/AKIAIOSFODNN7EXAMPLE'));

        $this->assertStringNotContainsString('AKIAIOSFODNN7EXAMPLE', $message);
        $this->assertStringContainsString('***', $message);
    }

    public function test_a_secret_too_short_to_mask_leaves_the_answer_whole(): void
    {
        $message = $this->failure($this->s3('http://'.self::UNRESOLVABLE.':1', '1'));

        $this->assertStringContainsString('http://'.self::UNRESOLVABLE.':1/my-bucket/', $message);
        $this->assertStringNotContainsString('***', $message);
    }

    public function test_the_answer_starts_with_the_driver_host_and_location(): void
    {
        $container = new BackupContainer;
        $container->driver = 'sftp';
        $container->location = '/backups';
        $container->credentials = ['host' => self::UNRESOLVABLE, 'port' => 1, 'username' => 'backup', 'password' => 'correct-horse-battery'];

        $message = $this->failure($container);

        $this->assertStringStartsWith('sftp '.self::UNRESOLVABLE.':1 /backups: Backup storage is not writable: ', $message);
        $this->assertStringNotContainsString('correct-horse-battery', $message);
    }

    public function test_a_store_missing_a_credential_says_which(): void
    {
        $container = new BackupContainer;
        $container->driver = 'sftp';
        $container->location = '/backups';
        $container->credentials = ['username' => 'backup', 'password' => 'hunter2'];

        $this->assertSame('sftp /backups: Missing backup storage credential: host (sftp).', $this->failure($container));
    }

    /**
     * The test fetched any address: an endpoint on the engine's loopback got a signed request from core, and the
     * link-local metadata address never answered and held an API worker for minutes.
     */
    public function test_a_loopback_or_link_local_server_is_refused_before_the_driver_is_asked(): void
    {
        $sftp = new BackupContainer;
        $sftp->driver = 'sftp';
        $sftp->location = '/backups';
        $sftp->credentials = ['host' => TestNetwork::LOOPBACK, 'port' => 1, 'username' => 'backup', 'password' => 'correct-horse-battery'];

        foreach ([$this->s3('http://'.TestNetwork::LOOPBACK.':1'), $this->s3('http://'.self::METADATA_NAME), $sftp] as $container) {
            $message = $this->failure($container);

            $this->assertStringContainsString('a loopback, link-local, multicast, reserved or documentation address', $message);
            $this->assertStringNotContainsString('Backup storage is not writable', $message);
        }
    }

    /** The SDK set no connect timeout and retried, so one test could hold its worker for minutes. */
    public function test_a_probe_bounds_its_s3_connection_and_a_backup_its_connect(): void
    {
        $probe = $this->s3Client(S3::forProbe($this->s3('http://'.self::UNRESOLVABLE)));
        $backup = $this->s3Client(S3::fromContainer($this->s3('http://'.self::UNRESOLVABLE)));

        $this->assertSame(['connect_timeout' => S3::CONNECT_TIMEOUT_SECONDS, 'timeout' => S3::PROBE_TIMEOUT_SECONDS], $this->requestOptions($probe));
        $this->assertSame(['connect_timeout' => S3::CONNECT_TIMEOUT_SECONDS], $this->requestOptions($backup));
    }

    /**
     * The `http` options the client gives every command it builds. getConfig('http') answers null: the SDK keeps them as
     * each command's `@http` defaults, not in its config.
     *
     * @return array<string, mixed>
     */
    private function requestOptions(S3Client $client): array
    {
        $http = $client->getCommand('HeadBucket', ['Bucket' => 'my-bucket'])['@http'];

        return array_intersect_key(is_array($http) ? $http : [], ['connect_timeout' => true, 'timeout' => true]);
    }

    private function s3Client(S3 $storage): S3Client
    {
        $read = static fn (object $object, string $property): mixed => (new \ReflectionProperty($object, $property))->getValue($object);

        return $read($read($read($storage, 'filesystem'), 'adapter'), 'client');
    }

    private function s3(string $endpoint, string $secret = 'wJalrXUtnFEMI-K7MDENG'): BackupContainer
    {
        $container = new BackupContainer;
        $container->driver = 's3';
        $container->location = 'my-bucket';
        $container->credentials = [
            'access_key_id' => 'AKIAIOSFODNN7EXAMPLE',
            'secret_access_key' => $secret,
            'region' => 'eu-west-1',
            'endpoint' => $endpoint,
            'use_path_style_endpoint' => true,
        ];

        return $container;
    }

    private function failure(BackupContainer $container): string
    {
        try {
            StorageProbe::check($container);
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }

        $this->fail('the store test passed');
    }
}
