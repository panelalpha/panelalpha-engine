<?php

namespace App\Integrations\Storage;

use App\Models\BackupContainer;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use InvalidArgumentException;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;

final class S3 extends AbstractStorage
{
    /** How long a connection to the endpoint may take to open; the SDK set none, so an address that never answers held its caller for minutes. */
    public const CONNECT_TIMEOUT_SECONDS = 10;

    /** How long a connection test's request may take in all; a backup's upload has no such bound. */
    public const PROBE_TIMEOUT_SECONDS = 20;

    public function __construct(
        private readonly FilesystemOperator $filesystem,
    ) {}

    public static function fromContainer(BackupContainer $container): self
    {
        return new self(self::filesystem($container, ['connect_timeout' => self::CONNECT_TIMEOUT_SECONDS]));
    }

    /** Bounded and tried once: the SDK's retries multiplied every wait of a test that could not connect. */
    public static function forProbe(BackupContainer $container): self
    {
        return new self(self::filesystem(
            $container,
            ['connect_timeout' => self::CONNECT_TIMEOUT_SECONDS, 'timeout' => self::PROBE_TIMEOUT_SECONDS],
            0,
        ));
    }

    public function put(string $key, $stream): void
    {
        try {
            $this->filesystem->writeStream($this->normalizeKey($key), $stream);
        } catch (UnableToWriteFile $exception) {
            throw new RuntimeException("Could not write backup object: {$key}: ".StorageFailure::reason($exception), 0, $exception);
        }
    }

    public function readStream(string $key)
    {
        try {
            return $this->filesystem->readStream($this->normalizeKey($key));
        } catch (UnableToReadFile $exception) {
            throw self::isMissing($exception)
                ? new RuntimeException("Backup object not found: {$key}", 0, $exception)
                : StorageUnavailableException::reading($key, $exception);
        }
    }

    public function delete(string $key): void
    {
        try {
            $this->filesystem->delete($this->normalizeKey($key));
        } catch (UnableToDeleteFile) {
        }
    }

    public function deletePrefix(string $prefix): void
    {
        $normalized = $this->normalizeRelativePath($prefix);
        if ($normalized === '') {
            return;
        }

        foreach ($this->filesystem->listContents($normalized, true) as $attributes) {
            if ($attributes->isFile()) {
                $this->filesystem->delete($attributes->path());
            }
        }
    }

    public function listFiles(string $prefix): array
    {
        $normalized = $this->normalizeRelativePath($prefix);

        try {
            $files = [];
            foreach ($this->filesystem->listContents($normalized, true) as $attributes) {
                if ($attributes instanceof FileAttributes) {
                    $files[$attributes->path()] = (int) ($attributes->fileSize() ?? $this->filesystem->fileSize($attributes->path()));
                }
            }
        } catch (UnableToListContents $exception) {
            throw new RuntimeException("Could not list backup objects under {$prefix}", 0, $exception);
        }
        ksort($files);

        return $files;
    }

    public function exists(string $key): bool
    {
        try {
            return $this->filesystem->fileExists($this->normalizeKey($key));
        } catch (UnableToCheckFileExistence $exception) {
            throw StorageUnavailableException::reading($key, $exception);
        }
    }

    public function size(string $key): int
    {
        try {
            return $this->filesystem->fileSize($this->normalizeKey($key));
        } catch (UnableToRetrieveMetadata $exception) {
            throw self::isMissing($exception)
                ? new RuntimeException("Backup object not found: {$key}", 0, $exception)
                : StorageUnavailableException::reading($key, $exception);
        }
    }

    public function test(): void
    {
        try {
            $this->filesystem->write(self::PROBE_FILE, 'ok');
            $this->filesystem->delete(self::PROBE_FILE);
        } catch (UnableToWriteFile|UnableToDeleteFile $exception) {
            throw new RuntimeException('Backup storage is not writable: '.$exception->reason(), 0, $exception);
        }
    }

    public function testReadable(): void
    {
        try {
            $this->filesystem->listContents('', false)->toArray();
        } catch (FilesystemException $exception) {
            throw new RuntimeException('Backup storage is not readable: '.$exception->getMessage(), 0, $exception);
        }
    }

    /** A failed connection or an error of the store itself, with no 404, says nothing about whether the object is there. */
    private static function isMissing(\Throwable $exception): bool
    {
        for ($e = $exception->getPrevious(); $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof AwsException) {
                return $e->getStatusCode() === 404;
            }
        }

        return true;
    }

    private function normalizeKey(string $key): string
    {
        $normalized = $this->normalizeRelativePath($key);
        if ($normalized === '') {
            throw new InvalidArgumentException('Invalid key.');
        }

        return $normalized;
    }

    /** @param  array<string, int>  $http  the SDK's `http` options */
    private static function filesystem(BackupContainer $container, array $http, ?int $retries = null): FilesystemOperator
    {
        $credentials = self::requireCredentials($container, 's3');
        $accessKeyId = self::requireCredential($credentials, 'access_key_id', 's3');
        $secretAccessKey = self::requireCredential($credentials, 'secret_access_key', 's3');

        $config = [
            'version' => 'latest',
            'region' => $credentials['region'] ?? 'us-east-1',
            'credentials' => [
                'key' => $accessKeyId,
                'secret' => $secretAccessKey,
            ],
            'http' => $http,
        ];
        if ($retries !== null) {
            $config['retries'] = $retries;
        }

        if (! empty($credentials['endpoint'])) {
            $config['endpoint'] = $credentials['endpoint'];
            $config['use_path_style_endpoint'] = (bool) ($credentials['use_path_style_endpoint'] ?? false);
        }

        $client = new S3Client($config);
        $adapter = new AwsS3V3Adapter($client, $container->location);

        return new Filesystem($adapter);
    }

    private static function requireCredentials(BackupContainer $container, string $driver): array
    {
        $credentials = $container->credentials;
        if (! is_array($credentials) || $credentials === []) {
            throw new InvalidArgumentException("Credentials are required for {$driver} backup storage.");
        }

        return $credentials;
    }

    private static function requireCredential(array $credentials, string $key, string $driver): string
    {
        $value = $credentials[$key] ?? null;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("Missing backup storage credential: {$key} ({$driver}).");
        }

        return $value;
    }
}
