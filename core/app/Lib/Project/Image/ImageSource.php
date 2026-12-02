<?php

namespace App\Lib\Project\Image;

use App\Lib\Deploy\Registry\ImageReference;
use App\Lib\Project\Create\CreateShape;
use App\Lib\Project\Create\SourceSpec;
use App\Models\User;

/**
 * A project that runs a published image as it is: the image, the port it answers on, the paths it keeps between
 * deploys and the command it starts with. The registry token is never part of it; the project keeps that as its
 * `registry-auth` login.
 */
final class ImageSource
{
    /**
     * @param  array<string, string>  $volumes  volume name => absolute path in the container
     * @param  string|list<string>|null  $command
     */
    private function __construct(
        public readonly string $image,
        public readonly ?int $port,
        public readonly array $volumes,
        public readonly string|array|null $command,
        public readonly ?string $username,
    ) {}

    public static function fromSpec(SourceSpec $source): self
    {
        return new self(
            (string) $source->image(),
            $source->port(),
            $source->volumes(),
            $source->command(),
            $source->registryUsername(),
        );
    }

    /** @param array<string, mixed> $data what {@see toArray()} wrote */
    public static function fromArray(array $data): self
    {
        $command = $data['command'] ?? null;

        return new self(
            (string) ($data['image'] ?? ''),
            is_int($data['port'] ?? null) ? $data['port'] : null,
            is_array($data['volumes'] ?? null) ? array_map('strval', $data['volumes']) : [],
            is_string($command) || is_array($command) ? $command : null,
            is_string($data['username'] ?? null) ? $data['username'] : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'image' => $this->image,
            'port' => $this->port,
            'volumes' => $this->volumes,
            'command' => $this->command,
            'username' => $this->username,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** Whether $user runs a published image: its recorded source is one. */
    public static function isSourceOf(User $user): bool
    {
        $source = $user->getDetails()['source'] ?? null;

        return is_array($source) && ($source['type'] ?? null) === CreateShape::SOURCE_IMAGE;
    }

    /**
     * What the project records as its source and GET /projects/{name} shows: never the token.
     *
     * @return array<string, mixed>
     */
    public function recorded(): array
    {
        return ['type' => CreateShape::SOURCE_IMAGE] + array_diff_key($this->toArray(), ['username' => true])
            + ($this->username !== null ? ['auth' => CreateShape::AUTH_TOKEN] : []);
    }

    public function reference(): ImageReference
    {
        return ImageReference::parse($this->image) ?? throw new \LogicException("Not an image reference: {$this->image}");
    }

    /**
     * This source with what the registry said filled in: the one port the image exposes when none was given, and
     * a named volume for every path the image declares that none was given for, so a redeploy keeps it.
     *
     * @param  list<int>  $exposed
     * @param  list<string>  $declared
     */
    public function completedWith(array $exposed, array $declared): self
    {
        $port = $this->port ?? (count($exposed) === 1 ? $exposed[0] : null);

        return new self($this->image, $port, $this->volumes + self::namedVolumes($declared, $this->volumes), $this->command, $this->username);
    }

    /**
     * @param  list<string>  $paths
     * @param  array<string, string>  $given
     * @return array<string, string>
     */
    private static function namedVolumes(array $paths, array $given): array
    {
        $named = [];
        foreach (array_diff($paths, array_values($given)) as $path) {
            $name = self::volumeName($path);
            if (! isset($given[$name])) {
                $named[$name] = $path;
            }
        }

        return $named;
    }

    private static function volumeName(string $path): string
    {
        $name = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($path)), '-');

        return $name !== '' ? $name : 'data';
    }
}
