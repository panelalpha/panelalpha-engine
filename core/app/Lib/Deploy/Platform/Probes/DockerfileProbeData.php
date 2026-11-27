<?php

namespace App\Lib\Deploy\Platform\Probes;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\ComposeFileInspector;
use App\Lib\Deploy\Compose\RepositoryImageService;
use App\Lib\Deploy\Detect\DockerfileFinder;
use App\Lib\Deploy\Detect\DockerfileStages;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Source\GitUrl;

/**
 * What a found Dockerfile contributes to a decision: its path, its port, and under `image_service` what the
 * repository's compose service running its image adds. That service's port counts only when the stage built
 * exposes none: `EXPOSE` wins.
 */
final class DockerfileProbeData
{
    public const IMAGE_SERVICE = 'image_service';

    /**
     * @return array<string, mixed>
     */
    public static function of(ProjectContext $context, string $dockerfile): array
    {
        $contents = $context->contents($dockerfile);
        $service = RepositoryImageService::find($dockerfile, self::composeFiles($context, $dockerfile), self::identity($context));
        $servicePort = $contents !== null && self::builtStageExposesNothing($contents) ? $service?->containerPort() : null;

        return array_filter([
            'dockerfile' => $dockerfile,
            'port_hint' => $servicePort ?? ($contents === null ? null : DockerfileFinder::exposedPortIn($contents)),
            self::IMAGE_SERVICE => $service === null ? null : self::taken($service, $servicePort),
        ], static fn ($value): bool => $value !== null);
    }

    private static function builtStageExposesNothing(string $contents): bool
    {
        return DockerfileFinder::exposedPortsIn(DockerfileStages::builtStageText($contents)) === [];
    }

    /**
     * @return array{file: string, service: string, matched_by: string, port: ?int, volumes: list<string>}|null
     */
    private static function taken(RepositoryImageService $service, ?int $port): ?array
    {
        $volumes = $service->volumePaths();
        if ($port === null && $volumes === []) {
            return null;
        }

        return [
            'file' => $service->file,
            'service' => $service->name,
            'matched_by' => $service->matchedBy,
            'port' => $port,
            'volumes' => $volumes,
        ];
    }

    /**
     * The repository's compose files beside the Dockerfile and at the root, the engine's own left out.
     *
     * @return array<string, ?string>
     */
    private static function composeFiles(ProjectContext $context, string $dockerfile): array
    {
        $files = [];
        foreach (array_unique([RepositoryImageService::normalise(dirname($dockerfile)), '']) as $dir) {
            $prefix = $dir === '' ? '' : $dir.'/';
            foreach (ProjectContext::entries($context->path($dir)) as $name) {
                if (self::isRepositoryComposeFile($context->path($prefix.$name), $name)) {
                    $files[$prefix.$name] = $context->contents($prefix.$name);
                }
            }
        }

        return $files;
    }

    private static function isRepositoryComposeFile(string $path, string $name): bool
    {
        return RepositoryImageService::isComposeFileName($name)
            && ! in_array($name, EngineArtifacts::reservedNames(), true)
            && ! ComposeFileInspector::isGeneratedBootstrapCompose($path);
    }

    private static function identity(ProjectContext $context): ?string
    {
        return $context->sourceUrl === null ? null : GitUrl::ownerAndRepo($context->sourceUrl);
    }
}
