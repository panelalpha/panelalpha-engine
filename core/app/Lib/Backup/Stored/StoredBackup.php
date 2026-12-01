<?php

namespace App\Lib\Backup\Stored;

use App\Exceptions\ProblemException;
use App\Lib\Task\CodedFailure;
use App\System\Project\Backup\PgsqlNotCarried;

/** A backup found in its store, a template or a project's: its manifest, checked, and what the folder holds beside it. */
final readonly class StoredBackup
{
    public const string KEY_MISMATCH = 'backup_key_mismatch';

    /** @param  array<string, int>  $objects  the folder's files, each key relative to the folder => its size */
    public function __construct(
        public StoredLocation $location,
        public StoredManifest $manifest,
        public array $objects,
    ) {}

    /** How a message names it, as `Template 'shop'` or `Backup 12 of 'shop'`. */
    public function name(): string
    {
        return ucfirst($this->location->label());
    }

    /** The bytes the folder holds, the manifest included. */
    public function sizeBytes(): int
    {
        return (int) array_sum($this->objects);
    }

    /** @return list<string> the items the manifest lists that are in the folder at the size it lists */
    public function itemsPresent(): array
    {
        $present = array_filter(
            $this->manifest->items(),
            fn (array $item): bool => ($this->objects[$item['file']] ?? null) === $item['size_bytes'],
        );

        return array_column($present, 'file');
    }

    /** @return list<string> the items the manifest lists that are not in the folder, or not at the size it lists */
    public function missing(): array
    {
        return array_values(array_diff($this->manifest->files(), $this->itemsPresent()));
    }

    public function isComplete(): bool
    {
        return $this->missing() === [];
    }

    /**
     * Why no project can be made from it; null when one can. A project needs its files and its databases together, every
     * item the manifest lists, every section a restore reads, and no PostgreSQL database.
     *
     * @return array{code: string, message: string}|null
     */
    public function refusal(): ?array
    {
        $key = $this->keyRefusal();
        if ($key !== null) {
            return ['code' => $key['code'], 'message' => $key['message']];
        }
        if (! $this->manifest->isWhole()) {
            return ['code' => 'backup_not_whole', 'message' => $this->name().' does not hold both the files and the databases of its '
                .'project, so no project can be made from it; the engine that wrote it restores it into the project it was taken of.'];
        }
        $unread = array_values(array_intersect($this->manifest->incomplete(), StoredManifest::RESTORED_SECTIONS));
        if ($unread !== []) {
            return ['code' => 'manifest_incomplete', 'message' => $this->name().' was written without the '.implode(', ', $unread)
                .' of its project, which a restore needs.'];
        }
        $pgsql = PgsqlNotCarried::named($this->manifest->items());
        if ($pgsql !== []) {
            return ['code' => PgsqlNotCarried::CODE, 'message' => PgsqlNotCarried::message($this->name(), $pgsql)];
        }
        if (! $this->isComplete()) {
            return ['code' => 'backup_items_missing', 'message' => $this->name().' lacks items its manifest lists, or holds them at another size: '
                .implode(', ', $this->missing()).'.'];
        }

        return null;
    }

    /** @return array{code: string, message: string, key_fingerprint: string}|null why this engine cannot read its secret values; null when it can */
    public function keyRefusal(): ?array
    {
        $fingerprint = $this->manifest->missingKey();
        if ($fingerprint === null) {
            return null;
        }

        return ['code' => self::KEY_MISMATCH, 'key_fingerprint' => $fingerprint, 'message' => $this->name().' has its secret values sealed with the '
            ."backup key {$fingerprint}, which this engine does not hold. Set that key on this engine to restore it."];
    }

    /** The failure of a task that finds the key gone: the code, and the fingerprint of the key the manifest needs as a fact. */
    public function keyFailure(): ?CodedFailure
    {
        $refusal = $this->keyRefusal();

        return $refusal === null
            ? null
            : new CodedFailure($refusal['code'], $refusal['message'], facts: ['key_fingerprint' => $refusal['key_fingerprint']]);
    }

    /** @throws ProblemException 409 `backup_key_mismatch`, naming the fingerprint of the key the manifest needs */
    public function assertReadable(string $field): void
    {
        $refusal = $this->keyRefusal();
        if ($refusal === null) {
            return;
        }
        $e = ProblemException::one($field, $refusal['code'], $refusal['message'], ['key_fingerprint' => $refusal['key_fingerprint']]);
        $e->status = ProblemException::STATUS_CONFLICT;

        throw $e;
    }

    /** @return array<string, mixed> what a list of the store's backups shows of it */
    public function summary(): array
    {
        return [
            ...$this->location->identity(),
            'created_at' => $this->manifest->createdAt(),
            'kind' => $this->manifest->kind(),
            'contents' => $this->manifest->contents(),
            'size_bytes' => $this->sizeBytes(),
            'runtime' => $this->manifest->runtime(),
            'encryption' => $this->manifest->encryption(),
        ];
    }

    /** @return array<string, mixed> what an inspect of it answers */
    public function toArray(): array
    {
        return [
            ...$this->location->identity(),
            'container_id' => $this->location->container->id,
            'size_bytes' => $this->sizeBytes(),
            'created_at' => $this->manifest->createdAt(),
            'encryption' => $this->manifest->encryption(),
            'manifest' => $this->manifest->document(),
            'items_present' => $this->itemsPresent(),
            'missing' => $this->missing(),
        ];
    }
}
