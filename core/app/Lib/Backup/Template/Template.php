<?php

namespace App\Lib\Backup\Template;

/** A template found in its store: its manifest, checked, and what the folder holds beside it. */
final readonly class Template
{
    /** @param  array<string, int>  $objects  the folder's files, each key relative to the folder => its size */
    public function __construct(
        public TemplateLocation $location,
        public TemplateManifest $manifest,
        public array $objects,
    ) {}

    public function name(): string
    {
        return $this->location->name;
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

    /** @return array<string, mixed> what GET /backup-containers/{container}/templates/{name} answers */
    public function toArray(): array
    {
        return [
            'name' => $this->name(),
            'container_id' => $this->location->container->id,
            'size_bytes' => $this->sizeBytes(),
            'created_at' => $this->manifest->createdAt(),
            'manifest' => $this->manifest->document(),
            'items_present' => $this->itemsPresent(),
            'missing' => $this->missing(),
        ];
    }
}
