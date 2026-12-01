<?php

namespace App\Lib\Backup\Template;

use App\Exceptions\ProblemException;
use App\Integrations\Storage\BackupStorage;
use App\Models\BackupContainer;
use App\System\Project\Backup\Manifest\BackupManifest;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * The templates in a backup store, read from the store alone: no row of this engine records one, so a template another
 * engine wrote is found the same way as one written here.
 */
class TemplateLibrary
{
    public const int STATUS_NOT_FOUND = 404;

    public const int STATUS_STORE_UNREACHABLE = 502;

    /** @var Closure(BackupContainer): BackupStorage */
    private Closure $storage;

    /** @param  null|callable(BackupContainer): BackupStorage  $storage  the store's storage; the container's own by default */
    public function __construct(?callable $storage = null)
    {
        $this->storage = $storage !== null
            ? Closure::fromCallable($storage)
            : static fn (BackupContainer $container): BackupStorage => $container->storage();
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
     * @throws ProblemException 404 `template_not_found` without a manifest, 422 `manifest_invalid`, 502 for a store that cannot be read
     */
    public function find(BackupContainer $container, string $name, string $field = 'name'): Template
    {
        if (! TemplateName::isValid($name)) {
            throw self::notFound($name, $field);
        }
        $location = new TemplateLocation($container, $name);
        $storage = $this->storage($container);
        $objects = $this->objects($storage, $location);
        if (! array_key_exists(BackupManifest::FILE, $objects)) {
            throw self::notFound($name, $field);
        }

        return new Template($location, $this->manifest($storage, $location, $field), $objects);
    }

    /** @throws ProblemException 409 `template_exists` when the name holds anything in the store, a half-written template too */
    public function assertFree(TemplateLocation $location, string $field = 'name'): void
    {
        if ($this->objects($this->storage($location->container), $location) !== []) {
            throw ProblemException::conflict($field, 'template_exists',
                "The store already holds a template named '{$location->name}'. Templates are never overwritten: pick "
                .'another name, or delete that template first.');
        }
    }

    /**
     * Every folder under the store's templates folder, by name, a folder without a manifest marked incomplete.
     *
     * @return list<array{name: string, complete: bool, size_bytes: int}>
     */
    public function list(BackupContainer $container): array
    {
        $folder = TemplateLocation::folder($container);
        $templates = [];
        foreach ($this->listed($this->storage($container), $folder) as $key => $size) {
            [$name, $file] = array_pad(explode('/', substr($key, strlen($folder)), 2), 2, '');
            if (! TemplateName::isValid($name)) {
                continue;
            }
            $templates[$name] ??= ['name' => $name, 'complete' => false, 'size_bytes' => 0];
            $templates[$name]['size_bytes'] += $size;
            $templates[$name]['complete'] = $templates[$name]['complete'] || $file === BackupManifest::FILE;
        }
        ksort($templates);

        return array_values($templates);
    }

    /** @return array<string, int> the folder's files, each key relative to the folder => its size */
    public function objects(BackupStorage $storage, TemplateLocation $location): array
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

    /** @throws ProblemException 422 `manifest_invalid` */
    public function manifest(BackupStorage $storage, TemplateLocation $location, string $field = 'name'): TemplateManifest
    {
        try {
            return TemplateManifest::parse($this->read($storage, $location->manifestKey()));
        } catch (InvalidArgumentException $e) {
            throw ProblemException::one($field, 'manifest_invalid', "Template '{$location->name}' has a manifest.json this engine does not take: ".$e->getMessage());
        }
    }

    /** @return array<string, int> */
    private function listed(BackupStorage $storage, string $prefix): array
    {
        try {
            return $storage->listFiles($prefix);
        } catch (Throwable $e) {
            throw self::unreachable($e);
        }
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
            $json = stream_get_contents($stream, TemplateManifest::MAX_BYTES + 1);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return is_string($json) ? $json : '';
    }

    private static function notFound(string $name, string $field): ProblemException
    {
        $e = ProblemException::one($field, 'template_not_found', "No template named '".mb_substr($name, 0, 80)."' in this store.");
        $e->status = self::STATUS_NOT_FOUND;

        return $e;
    }

    private static function unreachable(Throwable $e): ProblemException
    {
        $problem = ProblemException::one('container', 'store_unreachable', 'The backup store could not be read: '.$e->getMessage());
        $problem->status = self::STATUS_STORE_UNREACHABLE;

        return $problem;
    }
}
