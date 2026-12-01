<?php

namespace App\Integrations\Storage;

use App\Exceptions\BackupContainerReadOnlyException;

/** The storage of a read-only backup store: it reads and lists as the store's own, and refuses every write and delete. */
final class ReadOnlyStorage implements BackupStorage
{
    public function __construct(
        private readonly AbstractStorage $storage,
        private readonly string $container,
    ) {}

    public function put(string $key, $stream): void
    {
        throw $this->refusal("the object {$key} was not written");
    }

    public function readStream(string $key)
    {
        return $this->storage->readStream($key);
    }

    public function delete(string $key): void
    {
        throw $this->refusal("the object {$key} was not deleted");
    }

    public function deletePrefix(string $prefix): void
    {
        throw $this->refusal("the objects under {$prefix} were not deleted");
    }

    public function listFiles(string $prefix): array
    {
        return $this->storage->listFiles($prefix);
    }

    public function exists(string $key): bool
    {
        return $this->storage->exists($key);
    }

    public function size(string $key): int
    {
        return $this->storage->size($key);
    }

    /** Lists the location instead of writing a probe object into it. */
    public function test(): void
    {
        $this->storage->testReadable();
    }

    private function refusal(string $refused): BackupContainerReadOnlyException
    {
        return new BackupContainerReadOnlyException($this->container, $refused);
    }
}
