<?php

namespace App\Lib\Backup\Stored;

use App\Exceptions\ProblemException;
use App\Integrations\Storage\BackupStorage;
use App\Lib\Backup\ManifestKey\ManifestKeyring;
use App\Models\BackupContainer;
use App\System\Project\Backup\Manifest\BackupManifest;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * The backups a store holds with a manifest.json, read from the store alone: no row of this engine is asked, so one
 * another engine wrote is found the same way as one written here.
 */
class StoredBackups
{
    public const int STATUS_NOT_FOUND = 404;

    public const int STATUS_STORE_UNREACHABLE = 502;

    /** @var Closure(BackupContainer): BackupStorage */
    private Closure $storage;

    private ManifestKeyring $keys;

    private bool $givenStorage;

    /** @param  null|callable(BackupContainer): BackupStorage  $storage  the store's storage; the container's own by default */
    public function __construct(?callable $storage = null, ?ManifestKeyring $keys = null)
    {
        $this->keys = $keys ?? new ManifestKeyring;
        $this->givenStorage = $storage !== null;
        $this->storage = $storage !== null
            ? Closure::fromCallable($storage)
            : static fn (BackupContainer $container): BackupStorage => $container->storage();
    }

    /**
     * The same reads with a short deadline on the store ({@see BackupContainer::requestStorage()}), for an API request
     * that waits on them; a storage given to the constructor is kept.
     */
    public function withDeadline(): self
    {
        if ($this->givenStorage) {
            return $this;
        }
        $bounded = clone $this;
        $bounded->storage = static fn (BackupContainer $container): BackupStorage => $container->requestStorage();

        return $bounded;
    }

    /** @throws ProblemException 502 `store_unreachable` for a store this engine cannot open */
    public function storage(BackupContainer $container): BackupStorage
    {
        try {
            return ($this->storage)($container);
        } catch (Throwable $e) {
            throw self::unreachable($e);
        }
    }

    /**
     * @throws ProblemException 404 without a manifest, 422 `manifest_invalid` or `manifest_schema_unsupported`, 502 for a store that cannot be read
     */
    public function find(StoredLocation $location, string $field): StoredBackup
    {
        $storage = $this->storage($location->container);

        return $this->open($storage, $location, $this->objects($storage, $location), $field);
    }

    /**
     * The backup in a folder whose files are already listed.
     *
     * @param  array<string, int>  $objects  the folder's files, each key relative to the folder => its size
     */
    public function open(BackupStorage $storage, StoredLocation $location, array $objects, string $field): StoredBackup
    {
        if (! array_key_exists(BackupManifest::FILE, $objects)) {
            throw self::notFound($location, $field);
        }

        return new StoredBackup($location, $this->manifest($storage, $location, $field), $objects);
    }

    /** @return array<string, int> the folder's files, each key relative to the folder => its size */
    public function objects(BackupStorage $storage, StoredLocation $location): array
    {
        $prefix = $location->prefix();
        $objects = [];
        foreach ($this->listed($storage, $prefix) as $key => $size) {
            if (str_starts_with($key, $prefix)) {
                $objects[substr($key, strlen($prefix))] = $size;
            }
        }

        return $objects;
    }

    /** @return array<string, int> every object below $prefix, its key => its size; the whole store for an empty prefix */
    public function listed(BackupStorage $storage, string $prefix): array
    {
        try {
            return $storage->listFiles($prefix);
        } catch (Throwable $e) {
            throw self::unreachable($e);
        }
    }

    /** @throws ProblemException 422 `manifest_invalid`, or `manifest_schema_unsupported` for one a later engine wrote */
    public function manifest(BackupStorage $storage, StoredLocation $location, string $field): StoredManifest
    {
        return $this->manifestAt($storage, $location->manifestKey(), $location, $field);
    }

    /**
     * {@see manifest()} read from $key, where a backup row of this engine recorded it.
     *
     * @throws ProblemException 422 `manifest_invalid`, or `manifest_schema_unsupported` for one a later engine wrote
     */
    public function manifestAt(BackupStorage $storage, string $key, StoredLocation $location, string $field): StoredManifest
    {
        try {
            $manifest = StoredManifest::parse($this->read($storage, $key), $this->keys);
            $location->assertHolds($manifest);

            return $manifest;
        } catch (UnsupportedManifestVersion $e) {
            throw ProblemException::one($field, 'manifest_schema_unsupported', ucfirst($location->label()).' cannot be read by this engine: '.$e->getMessage());
        } catch (InvalidArgumentException $e) {
            throw ProblemException::one($field, 'manifest_invalid', ucfirst($location->label()).' has a manifest.json this engine does not take: '.$e->getMessage());
        }
    }

    public static function notFound(StoredLocation $location, string $field): ProblemException
    {
        $absence = $location->absence();
        $e = ProblemException::one($field, $absence['code'], $absence['message']);
        $e->status = self::STATUS_NOT_FOUND;

        return $e;
    }

    /** Read up to one byte past the cap, so a larger manifest is refused without being read whole. */
    private function read(BackupStorage $storage, string $key): string
    {
        try {
            $stream = $storage->readStream($key);
        } catch (Throwable $e) {
            throw self::unreachable($e);
        }

        try {
            $json = stream_get_contents($stream, StoredManifest::MAX_BYTES + 1);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return is_string($json) ? $json : '';
    }

    private static function unreachable(Throwable $e): ProblemException
    {
        $problem = ProblemException::one('container', 'store_unreachable', 'The backup store could not be read: '.$e->getMessage());
        $problem->status = self::STATUS_STORE_UNREACHABLE;

        return $problem;
    }
}
