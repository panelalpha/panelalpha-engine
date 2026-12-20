<?php

namespace App\Integrations\Storage;

use App\Models\BackupContainer;
use InvalidArgumentException;
use League\Flysystem\FileAttributes;
use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;

final class Ftp extends AbstractStorage
{
    /** The root is created as $rootPath from $outsideRoot, or as the root of $filesystem itself when that is not given. */
    public function __construct(
        private readonly FilesystemOperator $filesystem,
        private readonly ?FilesystemOperator $outsideRoot = null,
        private readonly string $rootPath = '',
    ) {}

    /** How long a connection test may wait on the server; FTP's own default is 90 seconds a step. */
    public const PROBE_TIMEOUT_SECONDS = 10;

    public static function fromContainer(BackupContainer $container): self
    {
        return self::opened($container, null);
    }

    public static function forProbe(BackupContainer $container): self
    {
        return self::opened($container, self::PROBE_TIMEOUT_SECONDS);
    }

    private static function opened(BackupContainer $container, ?int $timeout): self
    {
        if ($container->driver === 'sftp') {
            return new self(self::sftpFilesystem($container, $timeout));
        }

        return new self(
            new Filesystem(new FtpAdapter(self::ftpConnectionOptions($container, null, $timeout))),
            new Filesystem(new FtpAdapter(self::ftpConnectionOptions($container, self::ftpStartingDirectory($container->location), $timeout))),
            $container->location,
        );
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
            throw new RuntimeException("Backup object not found: {$key}", 0, $exception);
        } catch (FilesystemException $exception) {
            throw StorageUnavailableException::reading($key, $exception);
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

        $directories = $this->directoriesAbove($normalized);
        foreach ($this->filesystem->listContents($normalized, true) as $attributes) {
            if ($attributes->isDir()) {
                $directories[] = $attributes->path();

                continue;
            }
            $this->filesystem->delete($attributes->path());
        }

        $this->deleteEmptyDirectories($directories);
    }

    /**
     * The prefix and the directories above it, deepest first, the storage root excluded.
     *
     * @return list<string>
     */
    private function directoriesAbove(string $prefix): array
    {
        $parts = explode('/', $prefix);
        $directories = [];
        for ($depth = count($parts); $depth > 0; $depth--) {
            $directories[] = implode('/', array_slice($parts, 0, $depth));
        }

        return $directories;
    }

    /**
     * Best effort: the objects are already gone, so a failure only leaves empty directories.
     *
     * @param  list<string>  $directories
     */
    private function deleteEmptyDirectories(array $directories): void
    {
        usort($directories, static fn (string $a, string $b): int => substr_count($b, '/') <=> substr_count($a, '/'));
        foreach ($directories as $directory) {
            try {
                if ($this->filesystem->listContents($directory, false)->toArray() !== []) {
                    continue;
                }
                $this->filesystem->deleteDirectory($directory);
            } catch (UnableToDeleteDirectory|UnableToListContents) {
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

    /** A missing file is false; a server that refuses the connection or the login is no answer about it. */
    public function exists(string $key): bool
    {
        try {
            return $this->filesystem->fileExists($this->normalizeKey($key));
        } catch (FilesystemException $exception) {
            throw StorageUnavailableException::reading($key, $exception);
        }
    }

    public function size(string $key): int
    {
        try {
            return $this->filesystem->fileSize($this->normalizeKey($key));
        } catch (UnableToRetrieveMetadata $exception) {
            throw new RuntimeException("Backup object not found: {$key}", 0, $exception);
        } catch (FilesystemException $exception) {
            throw StorageUnavailableException::reading($key, $exception);
        }
    }

    public function test(): void
    {
        try {
            $this->createRoot();
            $this->filesystem->write(self::PROBE_FILE, 'ok');
            $this->filesystem->delete(self::PROBE_FILE);
        } catch (UnableToCreateDirectory|UnableToWriteFile|UnableToDeleteFile $exception) {
            throw new RuntimeException('Backup storage is not writable: '.$exception->reason(), 0, $exception);
        } catch (FilesystemException $exception) {
            throw new RuntimeException('Backup storage is not writable: '.$exception->getMessage(), 0, $exception);
        }
    }

    /** With the folders above it: a write only creates the folders above the file, and none for a file in the root. */
    private function createRoot(): void
    {
        ($this->outsideRoot ?? $this->filesystem)->createDirectory($this->rootPath);
    }

    public function testReadable(): void
    {
        try {
            $this->filesystem->listContents('', false)->toArray();
            $this->assertRootExists();
        } catch (FilesystemException $exception) {
            throw new RuntimeException('Backup storage is not readable: '.$exception->getMessage(), 0, $exception);
        }
    }

    /** SFTP lists a missing folder as an empty one. */
    private function assertRootExists(): void
    {
        if (! $this->filesystem->directoryExists('')) {
            throw new RuntimeException('Backup storage is not readable: the location does not exist');
        }
    }

    private function normalizeKey(string $key): string
    {
        $normalized = $this->normalizeRelativePath($key);
        if ($normalized === '') {
            throw new InvalidArgumentException('Invalid key.');
        }

        return $normalized;
    }

    private static function sftpFilesystem(BackupContainer $container, ?int $timeout = null): FilesystemOperator
    {
        $credentials = self::requireCredentials($container, $container->driver);
        $password = $credentials['password'] ?? '';
        $provider = new SftpConnectionProvider(
            host: self::requireCredential($credentials, 'host', $container->driver),
            username: self::requireCredential($credentials, 'username', $container->driver),
            password: $password !== '' ? $password : null,
            privateKey: $credentials['private_key'] ?? null,
            passphrase: $credentials['passphrase'] ?? null,
            port: (int) ($credentials['port'] ?? 22),
            timeout: $timeout ?? 10,
        );

        return new Filesystem(new SftpAdapter($provider, $container->location));
    }

    /** @internal Where a connection that can create the location starts: the server's top, or the login folder for a relative location. */
    public static function ftpStartingDirectory(string $location): string
    {
        return str_starts_with($location, '/') ? '/' : '';
    }

    /**
     * Ignores the PASV address the server sends back. pure-ftpd in the Engine answers with
     * `localhost`, and NAT setups can also send a private address, so data goes to the control host.
     * Folders are listed one at a time: a server's recursive `LIST -R` can head each folder with its absolute path,
     * which the adapter keeps, and those keys fall outside the relative prefix that was listed.
     *
     * @internal
     */
    public static function ftpConnectionOptions(BackupContainer $container, ?string $root = null, ?int $timeout = null): FtpConnectionOptions
    {
        $credentials = self::requireCredentials($container, $container->driver);
        $host = self::requireCredential($credentials, 'host', $container->driver);
        $username = self::requireCredential($credentials, 'username', $container->driver);

        return new FtpConnectionOptions(
            host: $host,
            root: $root ?? $container->location,
            username: $username,
            password: $credentials['password'] ?? '',
            port: (int) ($credentials['port'] ?? 21),
            ssl: $container->driver === 'ftps',
            timeout: $timeout ?? 90,
            ignorePassiveAddress: true,
            recurseManually: true,
        );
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
