<?php

namespace App\Lib\Deploy\Registry;

/**
 * An image reference as Docker reads it: `nginx`, `n8nio/n8n:1.2`, `ghcr.io/owner/app@sha256:…`, `registry.example.com:5000/app`.
 * The first path component is a registry host only with a dot, a port or as `localhost`; anything else is Docker Hub.
 */
final class ImageReference
{
    public const DOCKER_HUB = 'docker.io';

    private const DOCKER_HUB_API = 'registry-1.docker.io';

    private const DOCKER_HUB_ALIASES = ['docker.io', 'index.docker.io', 'registry-1.docker.io', 'registry.hub.docker.com'];

    private const HOST = '(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?)*(?::[0-9]{1,5})?)';

    private const COMPONENT = '[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*';

    private const TAG = '[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}';

    private const DIGEST = '[a-z0-9]+(?:[+._-][a-z0-9]+)*:[a-fA-F0-9]{32,}';

    private const MAX_LENGTH = 255;

    private function __construct(
        public readonly string $registry,
        public readonly string $repository,
        public readonly ?string $tag,
        public readonly ?string $digest,
    ) {}

    public static function parse(string $image): ?self
    {
        $image = trim($image);
        if ($image === '' || strlen($image) > self::MAX_LENGTH) {
            return null;
        }
        $pattern = '~^(?:(?<host>'.self::HOST.')/)?(?<path>'.self::COMPONENT.'(?:/'.self::COMPONENT.')*)'
            .'(?::(?<tag>'.self::TAG.'))?(?:@(?<digest>'.self::DIGEST.'))?$~';
        if (preg_match($pattern, $image, $parts) !== 1) {
            return null;
        }

        return self::fromParts($parts['host'], $parts['path'], $parts['tag'] ?? '', $parts['digest'] ?? '');
    }

    public static function isValid(string $image): bool
    {
        return self::parse($image) !== null;
    }

    private static function fromParts(string $host, string $path, string $tag, string $digest): ?self
    {
        if ($host !== '' && ! self::looksLikeHost($host)) {
            if (preg_match('~^'.self::COMPONENT.'$~', $host) !== 1) {
                return null;
            }
            $path = $host.'/'.$path;
            $host = '';
        }
        $registry = self::registryOf($host);
        if ($registry === self::DOCKER_HUB && ! str_contains($path, '/')) {
            $path = 'library/'.$path;
        }

        return new self($registry, $path, $tag !== '' ? $tag : null, $digest !== '' ? strtolower($digest) : null);
    }

    private static function looksLikeHost(string $component): bool
    {
        return str_contains($component, '.') || str_contains($component, ':') || $component === 'localhost';
    }

    private static function registryOf(string $host): string
    {
        $host = strtolower($host);

        return $host === '' || in_array($host, self::DOCKER_HUB_ALIASES, true) ? self::DOCKER_HUB : $host;
    }

    /** The host the registry API answers on: Docker Hub's is not docker.io. */
    public function apiHost(): string
    {
        return $this->registry === self::DOCKER_HUB ? self::DOCKER_HUB_API : $this->registry;
    }

    public function isDockerHub(): bool
    {
        return $this->registry === self::DOCKER_HUB;
    }

    /** What the registry is asked for: the digest when there is one, else the tag, else `latest`. */
    public function reference(): string
    {
        return $this->digest ?? $this->tag ?? 'latest';
    }

    /** The last path component, as a name: `n8n` for `docker.n8n.io/n8nio/n8n:1.0`. */
    public function name(): string
    {
        $parts = explode('/', $this->repository);

        return (string) end($parts);
    }
}
