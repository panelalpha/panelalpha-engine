<?php

namespace App\Lib\Deploy\Registry;

use Illuminate\Http\Client\Response;

/**
 * Asks an image's own registry about it, as `docker pull` would before downloading anything: Docker Hub, ghcr.io,
 * quay.io, GitLab, a self-hosted `registry:2`. Anonymous, or with the project's login for that registry, through the
 * token handshake every registry speaks.
 */
class RegistryClient
{
    public const ACCEPT = 'application/vnd.oci.image.index.v1+json, '
        .'application/vnd.docker.distribution.manifest.list.v2+json, '
        .'application/vnd.oci.image.manifest.v1+json, '
        .'application/vnd.docker.distribution.manifest.v2+json';

    private ?string $authorization = null;

    public function __construct(
        private readonly RegistryHttp $http,
        private readonly string $architecture = '',
    ) {}

    public function lookup(ImageReference $image, ?RegistryCredential $login = null): ImageLookup
    {
        $this->authorization = null;
        try {
            return $this->inspect($image, $login);
        } catch (\Throwable $e) {
            return ImageLookup::failed(ImageLookup::UNKNOWN, $e->getMessage());
        }
    }

    private function inspect(ImageReference $image, ?RegistryCredential $login): ImageLookup
    {
        $response = $this->authorized($image, $login, $this->manifestUrl($image, $image->reference()));
        $refused = $this->refusal($response);
        if ($refused !== null) {
            return $refused;
        }
        $manifest = $this->platformManifest($image, (array) $response->json());
        if ($manifest === null) {
            return ImageLookup::failed(ImageLookup::NO_PLATFORM, 'linux/'.$this->architecture());
        }

        return $this->configOf($image, $manifest);
    }

    /** The manifest asked for anonymously first, then again with whatever the registry's challenge asks for. */
    private function authorized(ImageReference $image, ?RegistryCredential $login, string $url): Response
    {
        $response = $this->fetch($url);
        if ($response->status() !== 401) {
            return $response;
        }
        $challenge = RegistryChallenge::parse((string) $response->header('WWW-Authenticate'));
        $this->authorization = match (true) {
            $challenge === null => null,
            $challenge->isBearer() => $this->bearer($challenge, $image, $login),
            default => $login?->basic(),
        };

        return $this->authorization === null ? $response : $this->fetch($url);
    }

    private function bearer(RegistryChallenge $challenge, ImageReference $image, ?RegistryCredential $login): ?string
    {
        $url = $challenge->tokenUrl($image->repository);
        if ($url === null) {
            return null;
        }
        $answer = $this->http->get($url, $login !== null ? ['Authorization' => $login->basic()] : []);
        $token = $answer->successful() ? ($answer->json('token') ?? $answer->json('access_token')) : null;

        return is_string($token) && $token !== '' ? 'Bearer '.$token : null;
    }

    private function refusal(Response $response): ?ImageLookup
    {
        return match (true) {
            $response->successful() => null,
            $response->status() === 404 => ImageLookup::failed(ImageLookup::NOT_FOUND),
            in_array($response->status(), [401, 403], true) => ImageLookup::failed(ImageLookup::DENIED, self::registryError($response)),
            default => ImageLookup::failed(ImageLookup::UNKNOWN, 'HTTP '.$response->status().' '.self::registryError($response)),
        };
    }

    /**
     * An index names one manifest per platform; this host's is followed. A plain manifest is taken as it is.
     *
     * @param  array<string, mixed>  $manifest
     * @return ?array<string, mixed>
     */
    private function platformManifest(ImageReference $image, array $manifest): ?array
    {
        if (! is_array($manifest['manifests'] ?? null)) {
            return $manifest;
        }
        $digest = $this->platformDigest($manifest['manifests']);
        if ($digest === null) {
            return null;
        }
        $response = $this->fetch($this->manifestUrl($image, $digest));

        return $response->successful() ? (array) $response->json() : null;
    }

    /** @param array<mixed> $entries */
    private function platformDigest(array $entries): ?string
    {
        foreach ($entries as $entry) {
            $platform = is_array($entry) ? ($entry['platform'] ?? []) : [];
            if (($platform['os'] ?? '') === 'linux' && ($platform['architecture'] ?? '') === $this->architecture()
                && is_string($entry['digest'] ?? null)) {
                return $entry['digest'];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $manifest */
    private function configOf(ImageReference $image, array $manifest): ImageLookup
    {
        $digest = $manifest['config']['digest'] ?? null;
        if (! is_string($digest) || $digest === '') {
            return ImageLookup::found([], []);
        }
        $response = $this->fetch("https://{$image->apiHost()}/v2/{$image->repository}/blobs/{$digest}");
        $config = $response->successful() ? (array) (json_decode($response->body(), true) ?? []) : [];
        $declared = is_array($config['config'] ?? null) ? $config['config'] : [];

        return ImageLookup::found(self::ports($declared['ExposedPorts'] ?? null), self::volumes($declared['Volumes'] ?? null));
    }

    /** @return list<int> the TCP ports `EXPOSE` named, in order */
    private static function ports(mixed $exposed): array
    {
        $ports = [];
        foreach (is_array($exposed) ? array_keys($exposed) : [] as $key) {
            if (preg_match('#^(\d{1,5})(?:/tcp)?$#i', (string) $key, $match) === 1 && (int) $match[1] > 0 && (int) $match[1] <= 65535) {
                $ports[] = (int) $match[1];
            }
        }
        sort($ports);

        return array_values(array_unique($ports));
    }

    /** @return list<string> the absolute paths `VOLUME` named */
    private static function volumes(mixed $declared): array
    {
        $paths = array_filter(
            is_array($declared) ? array_map('strval', array_keys($declared)) : [],
            static fn (string $path): bool => str_starts_with($path, '/'),
        );
        sort($paths);

        return $paths;
    }

    private function fetch(string $url): Response
    {
        $headers = ['Accept' => self::ACCEPT];
        if ($this->authorization !== null) {
            $headers['Authorization'] = $this->authorization;
        }

        return $this->http->get($url, $headers);
    }

    private function manifestUrl(ImageReference $image, string $reference): string
    {
        return "https://{$image->apiHost()}/v2/{$image->repository}/manifests/{$reference}";
    }

    private static function registryError(Response $response): string
    {
        $message = $response->json('errors.0.message');

        return is_string($message) ? $message : '';
    }

    private function architecture(): string
    {
        if ($this->architecture !== '') {
            return $this->architecture;
        }

        return match (php_uname('m')) {
            'aarch64', 'arm64' => 'arm64',
            default => 'amd64',
        };
    }
}
