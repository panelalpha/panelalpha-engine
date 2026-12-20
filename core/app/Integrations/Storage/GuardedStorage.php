<?php

namespace App\Integrations\Storage;

use App\Models\BackupContainer;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * A remote store's storage as every caller gets it. A server no backup store can be is refused before it is contacted,
 * and the store's credentials are masked in every error raised here: those errors are kept in backup rows, task details
 * and task logs, which a project's own token can read.
 */
final class GuardedStorage implements BackupStorage
{
    private ?string $refusal = null;

    private bool $serverChecked = false;

    public function __construct(
        public readonly BackupStorage $storage,
        private readonly BackupContainer $container,
    ) {}

    public function put(string $key, $stream): void
    {
        $this->guarded(fn () => $this->storage->put($key, $stream), false);
    }

    public function readStream(string $key)
    {
        return $this->guarded(fn () => $this->storage->readStream($key), true);
    }

    public function delete(string $key): void
    {
        $this->guarded(fn () => $this->storage->delete($key), false);
    }

    public function deletePrefix(string $prefix): void
    {
        $this->guarded(fn () => $this->storage->deletePrefix($prefix), false);
    }

    public function listFiles(string $prefix): array
    {
        return $this->guarded(fn (): array => $this->storage->listFiles($prefix), true);
    }

    public function exists(string $key): bool
    {
        return $this->guarded(fn (): bool => $this->storage->exists($key), true);
    }

    public function size(string $key): int
    {
        return $this->guarded(fn (): int => $this->storage->size($key), true);
    }

    public function test(): void
    {
        $this->guarded(fn () => $this->storage->test(), false);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  bool  $read  a refused read says the store is unavailable, as a store that does not answer does
     * @return T
     */
    private function guarded(Closure $call, bool $read): mixed
    {
        $refusal = $this->refusal();
        if ($refusal !== null) {
            throw $read ? new StorageUnavailableException($refusal) : new RuntimeException($refusal);
        }

        try {
            return $call();
        } catch (Throwable $e) {
            throw $this->masked($e);
        }
    }

    /** Resolved once, on first use: a storage that is opened and never used contacts nothing. */
    private function refusal(): ?string
    {
        if (! $this->serverChecked) {
            $this->refusal = $this->container->refusedServer();
            $this->serverChecked = true;
        }

        return $this->refusal;
    }

    /**
     * The same kind of error without the secret. The cause is left out: it holds the store's own message, which a
     * caller that reads the chain would bring back.
     */
    private function masked(Throwable $e): Throwable
    {
        $message = $this->container->maskSecrets($e->getMessage());
        if ($message === $e->getMessage()) {
            return $e;
        }

        return match (true) {
            $e instanceof StorageUnavailableException => new StorageUnavailableException($message, (int) $e->getCode()),
            $e instanceof InvalidArgumentException => new InvalidArgumentException($message, (int) $e->getCode()),
            default => new RuntimeException($message, (int) $e->getCode()),
        };
    }
}
