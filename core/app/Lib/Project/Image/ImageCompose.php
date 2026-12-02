<?php

namespace App\Lib\Project\Image;

use App\Lib\Deploy\Compose\GeneratedCompose;
use App\Lib\Deploy\Env\ComposeEnvFiles;
use Symfony\Component\Yaml\Yaml;

/**
 * The `docker-compose.yml` an image project deploys: one service running the image, its port published, its
 * volumes named so they outlive a redeploy, and the project's `.env` read, which carries its env_vars.
 */
final class ImageCompose
{
    public const FILE = 'docker-compose.yml';

    /** The engine's own name for the service that runs the application, which hints and cron jobs name too. */
    public const SERVICE = GeneratedCompose::APP_SERVICE;

    private const INLINE_DEPTH = 4;

    private const INDENT = 2;

    public static function render(ImageSource $source): string
    {
        return Yaml::dump(self::compose($source), self::INLINE_DEPTH, self::INDENT, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP);
    }

    /** @return array<string, mixed> */
    public static function compose(ImageSource $source): array
    {
        $compose = ['services' => [self::SERVICE => self::service($source)]];
        if ($source->volumes !== []) {
            $compose['volumes'] = array_map(static fn (): \stdClass => new \stdClass, $source->volumes);
        }

        return $compose;
    }

    /** @return array<string, mixed> */
    private static function service(ImageSource $source): array
    {
        return array_filter([
            'image' => $source->image,
            'restart' => 'unless-stopped',
            'env_file' => [ComposeEnvFiles::optional('.env')],
            'command' => $source->command,
            'ports' => $source->port !== null ? ["{$source->port}:{$source->port}"] : null,
            'volumes' => self::mounts($source->volumes),
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * @param  array<string, string>  $volumes
     * @return list<string>
     */
    private static function mounts(array $volumes): array
    {
        $mounts = [];
        foreach ($volumes as $name => $path) {
            $mounts[] = "{$name}:{$path}";
        }

        return $mounts;
    }
}
