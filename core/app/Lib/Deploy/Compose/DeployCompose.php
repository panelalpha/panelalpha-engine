<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\CacheManager\BuildCache;
use App\Lib\Deploy\CacheManager\ImageTransfer;
use App\Lib\Deploy\DetectProjectStrategy;
use App\Lib\Deploy\Env\ComposeEnvFiles;
use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Probes\DockerfileProbeData;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\Images;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Deploy\Sidecar\ServiceRole;
use Symfony\Component\Yaml\Yaml;

/**
 * The docker-compose.yml the engine writes for a detected strategy: a repo's
 * Dockerfile, a platform the engine builds, a static site from disk, or an
 * image Railpack produced. Shared parts live in GeneratedCompose.
 */
class DeployCompose
{
    private const STATIC_HOST_PORT = '8080:80';

    private const HTTP_HOST_PORT = 8080;

    /** Images seeded from the host cache per compose file, at most. */
    private const IMAGE_REF_LIMIT = 6;

    /**
     * Strategies that already have a runnable image, or bind-mount the project onto
     * a stock one (PHP, a host-run project): `up` skips the build and the base-image pull,
     * since `up --build` fails on a service without `build:`.
     */
    public static function skipBuild(?string $strategy, ?string $runtime = null): bool
    {
        return $runtime === PlatformManifest::RUNTIME_NGINX
            || $runtime === PlatformManifest::RUNTIME_PHP
            || StandaloneNodeServe::isStandaloneStrategy($strategy)
            || HostRunProject::isStrategy($strategy)
            || in_array($strategy, [Strategies::STATIC, Strategies::FALLBACK, Strategies::RAILPACK], true);
    }

    /**
     * Compiled on the host, then served by nginx or a stock Node image as what the build wrote decides: a static build,
     * a standalone Nitro server or a host-run project.
     */
    public static function servedFromHostBuild(?string $strategy, ?string $runtime): bool
    {
        return $runtime === PlatformManifest::RUNTIME_NGINX
            || StandaloneNodeServe::isStandaloneStrategy($strategy)
            || HostRunProject::isStrategy($strategy);
    }

    /**
     * `up -d` recreates a service only when its definition changes, and for a mounted
     * project nothing does, so the old container would keep serving the previous
     * build (Nitro's `.output` is even deleted under it) or nginx config.
     */
    public static function forceRecreate(?string $strategy, ?string $runtime = null): bool
    {
        return $runtime === PlatformManifest::RUNTIME_PHP
            || $runtime === PlatformManifest::RUNTIME_NGINX
            || in_array($strategy, [Strategies::STATIC, Strategies::FALLBACK], true)
            || HostRunProject::isStrategy($strategy)
            || StandaloneNodeServe::isStandaloneStrategy($strategy);
    }

    /**
     * Skip the inner-Docker reclaim probe (`df` + `docker buildx du`). Static
     * HTML and Vite/Astro nginx output are small builds; the probe itself is
     * often slower than the compile. PHP and SSR still reclaim.
     */
    public static function skipReclaimBeforeBuild(?string $strategy, ?string $runtime = null): bool
    {
        return self::skipBuild($strategy) || $runtime === PlatformManifest::RUNTIME_NGINX;
    }

    /**
     * The nginx that serves a project directory as it stands. The config is mounted because the image default
     * serves only `index.html`. `.env` is optional, as an account with no sources gets its welcome page without one.
     */
    public static function staticNginx(): string
    {
        return GeneratedCompose::render([
            'image' => Images::NGINX_IMAGE,
            'ports' => [self::STATIC_HOST_PORT],
            'volumes' => [
                './:/usr/share/nginx/html/:ro',
                './'.NginxConfig::FILENAME.':/etc/nginx/conf.d/default.conf:ro',
            ],
            'env_file' => [ComposeEnvFiles::optional('.env')],
            'labels' => [GeneratedCompose::LABEL => DetectProjectStrategy::COMPOSE_GENERATED_LABEL],
        ]);
    }

    /**
     * The repository builds its own image but still needs the rest of its stack:
     * the database, the cache and the environment pointing at them live outside
     * the Dockerfile, and $decision carries them in the shape framework() uses.
     *
     * @param array{
     *   build_args?: array<string, string>,
     *   build_cache_from?: list<string>,
     *   build_target?: string,
     *   env?: array<string, string|int>,
     *   sidecars?: array<string, array<string, mixed>>,
     *   volumes?: array<string, mixed>,
     *   depends_on?: list<string>,
     * } $decision
     */
    public static function dockerfile(string $dockerfile, int $port, array $decision = []): string
    {
        $service = [
            'build' => self::buildContext(
                $dockerfile,
                ComposeValues::stringMap($decision['build_args'] ?? null),
                ComposeValues::stringList($decision['build_cache_from'] ?? null),
                is_string($decision['build_target'] ?? null) ? $decision['build_target'] : null
            ),
            'ports' => [self::hostPortFor($port).':'.$port],
            'restart' => 'unless-stopped',
            'labels' => [GeneratedCompose::LABEL => 'dockerfile'],
            'env_file' => ['.env'],
        ];
        $service = self::withBuiltImageTag($service, $decision);
        [$service, $decision] = self::withAppMounts($service, $decision);
        $service = self::withTerminal($service, $decision);
        $service = self::withAppStart($service, $decision);
        [$service, $decision] = self::withDeclaredVolumes($service, $decision);

        return GeneratedCompose::render($service + self::optional($decision), $decision);
    }

    /**
     * Tag the build with the name a sibling service refers to it by (dpaste's
     * `migration: image: app`), or Compose refuses with `pull access denied`.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function withBuiltImageTag(array $service, array $decision): array
    {
        $image = self::builtImageName($decision['build_image'] ?? null);
        if ($image !== null) {
            $service['image'] = $image;
        }

        return $service;
    }

    /**
     * The volumes the file's own app service mounted, each declared: the replacement
     * serves the same app, and Compose refuses a mount of an undeclared volume.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $decision
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function withAppMounts(array $service, array $decision): array
    {
        $appMounts = self::stringMounts($decision['app_mounts'] ?? null);
        if ($appMounts === []) {
            return [$service, $decision];
        }

        $service['volumes'] = $appMounts;
        $carried = is_array($decision['volumes'] ?? null) ? $decision['volumes'] : [];
        foreach ($appMounts as $mount) {
            $carried[explode(':', $mount)[0]] ??= null;
        }
        $decision['volumes'] = $carried;

        return [$service, $decision];
    }

    /**
     * `tty` / `stdin_open` as the repository's own service set them: a CMD ending
     * in `exec bash` exits at once without a terminal.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function withTerminal(array $service, array $decision): array
    {
        foreach (['tty', 'stdin_open'] as $key) {
            if (($decision[$key] ?? null) === true) {
                $service[$key] = true;
            }
        }

        return $service;
    }

    /**
     * The `entrypoint` and `command` the repository's own compose service runs the image with, when the Dockerfile's
     * CMD only prints help (`app_start`, {@see DockerfileProbeData}).
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function withAppStart(array $service, array $decision): array
    {
        $start = is_array($decision['app_start'] ?? null) ? $decision['app_start'] : [];
        foreach (['entrypoint', 'command'] as $key) {
            $value = $start[$key] ?? null;
            if ((is_string($value) && trim($value) !== '') || (is_array($value) && $value !== [])) {
                $service[$key] = $value;
            }
        }

        return $service;
    }

    /**
     * Compose volume strings, from a decision value that may be anything.
     *
     * @param  mixed  $value
     * @return list<string>
     */
    private static function stringMounts($value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $mounts = [];
        foreach ($value as $mount) {
            if (is_string($mount) && trim($mount) !== '') {
                $mounts[] = trim($mount);
            }
        }

        return $mounts;
    }

    /**
     * Docker Hub's official runtime and web server images, beside the datastores {@see ServiceRole} knows.
     *
     * @var list<string>
     */
    private const OFFICIAL_IMAGES = [
        'alpine', 'debian', 'ubuntu', 'busybox', 'node', 'python', 'php', 'ruby', 'golang', 'rust', 'openjdk',
        'eclipse-temurin', 'maven', 'gradle', 'composer', 'nginx', 'httpd', 'caddy', 'traefik',
    ];

    /**
     * The local tag a repo's own compose gives the image it builds, when its app
     * service declares one. Only a name with no registry in it, and not an official image's. A trailing `:tag`
     * is kept — `image: myapp:latest` beside a `build:` names no registry, since a
     * registry reference needs a `/` — and travels with the name verbatim. A variable is read at its default, as
     * Compose names the image when nothing sets it (`xrk-agt:${XRK_DOCKER_TAG:-latest}` is `xrk-agt:latest`).
     */
    private static function builtImageName(mixed $declared): ?string
    {
        $name = is_string($declared) ? self::atDefaults(trim($declared)) : null;
        if ($name === null || $name === '' || str_contains($name, '/') || str_contains($name, '@')) {
            return null;
        }

        $colon = strrpos($name, ':');
        $repository = $colon === false ? $name : substr($name, 0, $colon);
        $tag = $colon === false ? null : substr($name, $colon + 1);
        if (! self::isSafeTag($repository) || ($tag !== null && ! self::isSafeTag($tag)) || self::isOfficialImage($repository)) {
            return null;
        }

        return $name;
    }

    /** An official image the account builds from or runs, which a build tagged with its name would shadow there. */
    private static function isOfficialImage(string $repository): bool
    {
        return in_array(strtolower($repository), self::OFFICIAL_IMAGES, true)
            || ServiceRole::isKnownDatastore('', ['image' => $repository]);
    }

    /** $value interpolated with no variable set, or null when that is not one value. */
    private static function atDefaults(string $value): ?string
    {
        if (! str_contains($value, '$')) {
            return $value;
        }
        $candidates = ComposeInterpolation::candidates($value, []);

        return $candidates !== null && count($candidates) === 1 ? $candidates[0] : null;
    }

    private static function isSafeTag(string $name): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9._-]*$/i', $name) === 1;
    }

    /**
     * The tag a repository's own compose gives the image it builds, when another
     * service in that file refers to it by name: Compose will not start a service
     * whose `image:` names something nothing provides. The app service is tried
     * first, then any build service whose bare tag a sibling references.
     */
    public static function builtImageNameFromYaml(string $composeYaml): ?string
    {
        $services = self::parsedServices($composeYaml);

        return self::appServiceImageName($services) ?? self::referencedBuildImageName($services);
    }

    /** @param array<mixed> $services */
    private static function appServiceImageName(array $services): ?string
    {
        $app = $services[GeneratedCompose::APP_SERVICE] ?? null;
        if (! is_array($app) || ! isset($app['build'])) {
            return null;
        }

        return self::builtImageName($app['image'] ?? null);
    }

    /**
     * The tag of the first build service a sibling's `image:` refers to. Both sides
     * are normalised, so an untagged name and `:latest` compare equal.
     *
     * @param  array<mixed>  $services
     */
    private static function referencedBuildImageName(array $services): ?string
    {
        $referenced = [];
        foreach ($services as $service) {
            if (! is_array($service) || isset($service['build'])) {
                continue;
            }
            $image = ImageTransfer::normalizeImageRef($service['image'] ?? null);
            if ($image !== null) {
                $referenced[strtolower($image)] = true;
            }
        }
        foreach ($services as $service) {
            if (! is_array($service) || ! isset($service['build'])) {
                continue;
            }
            $declared = self::builtImageName($service['image'] ?? null);
            $normalized = $declared === null ? null : ImageTransfer::normalizeImageRef($declared);
            if ($normalized !== null && isset($referenced[strtolower($normalized)])) {
                return $declared;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    public static function framework(array $decision, int $port, ?string $publicUrl = null): string
    {
        $service = FrameworkService::for($decision, $port, $publicUrl);
        if (isset($service['build'])) {
            return GeneratedCompose::render(self::withBuiltImageTag($service, $decision), $decision);
        }
        $decision = self::withoutSidecarsOnTheBuiltImage($decision);

        return GeneratedCompose::render(FrameworkService::for($decision, $port, $publicUrl), $decision);
    }

    /**
     * A recipe that builds nothing (the mounted PHP or Node project, nginx) gives the tag the repository's compose built
     * its app under to no image, so a kept service running it (FarmBot's `delayed_job` on `farmbot_web`) would be pulled
     * from Docker Hub and fail the deploy.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function withoutSidecarsOnTheBuiltImage(array $decision): array
    {
        $built = ImageTransfer::normalizeImageRef(self::builtImageName($decision['build_image'] ?? null));
        if ($built === null || ! is_array($decision['sidecars'] ?? null)) {
            return $decision;
        }

        $dropped = [];
        foreach ($decision['sidecars'] as $name => $sidecar) {
            if (is_array($sidecar) && ! isset($sidecar['build'])
                && strcasecmp((string) ImageTransfer::normalizeImageRef($sidecar['image'] ?? null), $built) === 0
            ) {
                $dropped[strtolower((string) $name)] = true;
                unset($decision['sidecars'][$name]);
            }
        }
        foreach ($decision['sidecars'] as $name => $sidecar) {
            if (is_array($sidecar)) {
                $decision['sidecars'][$name] = ServiceDependencies::withoutDropped($sidecar, $dropped);
            }
        }
        if (is_array($decision['depends_on'] ?? null)) {
            $decision['depends_on'] = array_values(array_filter(
                $decision['depends_on'],
                static fn (mixed $name): bool => ! is_string($name) || ! isset($dropped[strtolower($name)])
            ));
        }

        return $decision;
    }

    /** The image Railpack built in the account, outside compose: no registry has it to pull. */
    public static function railpack(string $imageName, int $port): string
    {
        return GeneratedCompose::render([
            'image' => $imageName,
            'pull_policy' => 'never',
            'ports' => ["{$port}:{$port}"],
            'restart' => 'unless-stopped',
            'labels' => [GeneratedCompose::LABEL => 'railpack'],
        ]);
    }

    /**
     * Distinct pullable images a compose file references, seeded from the host
     * cache instead of pulled through the inner daemon's nested NAT. Capped so a
     * dozen sidecars do not serialise a dozen host pulls. A name the file builds
     * itself is the build's own tag, not something a registry has.
     *
     * @param  list<string>|null  $activeProfiles  when given, a service behind
     *                                             any other `profiles:` is skipped: `compose up` will not start it
     * @param  array<string, list<?string>|string>|null  $env  when given, `image:`
     *                                                         is interpolated as Compose would ({@see resolvedImageRef()})
     * @return list<string>
     */
    public static function imageRefs(string $composeYaml, int $limit = self::IMAGE_REF_LIMIT, ?array $activeProfiles = null, ?array $env = null): array
    {
        $services = self::servicesIn($composeYaml);
        $builtHere = self::imagesBuiltHere($services, $env);

        $images = [];
        foreach ($services as $service) {
            if (isset($service['build']) || ! self::isActive($service, $activeProfiles)) {
                continue;
            }
            $image = self::serviceImageRef($service, $env);
            if ($image === null || in_array(strtolower($image), $builtHere, true) || in_array($image, $images, true)) {
                continue;
            }
            $images[] = $image;
            if (count($images) >= $limit) {
                break;
            }
        }

        return $images;
    }

    /**
     * The `build:` of every service `compose up` would build.
     *
     * @param  list<string>|null  $activeProfiles  null: every service counts
     * @return list<array<string, mixed>|string>
     */
    public static function buildSpecs(string $composeYaml, ?array $activeProfiles = null): array
    {
        $specs = [];
        foreach (self::servicesIn($composeYaml) as $service) {
            $build = $service['build'] ?? null;
            if ((is_array($build) || is_string($build)) && self::isActive($service, $activeProfiles)) {
                $specs[] = $build;
            }
        }

        return $specs;
    }

    /**
     * Whether `compose up` starts this service: a service behind a profile nobody asked for does not.
     *
     * @param  array<string, mixed>  $service
     * @param  list<string>|null  $activeProfiles  null: every service counts
     */
    public static function isActive(array $service, ?array $activeProfiles = null): bool
    {
        $profiles = array_filter((array) ($service['profiles'] ?? []), static fn ($p): bool => is_string($p) && trim($p) !== '');
        if ($activeProfiles === null || $profiles === [] || in_array('*', $activeProfiles, true)) {
            return true;
        }

        return array_intersect($profiles, $activeProfiles) !== [];
    }

    /**
     * Every normalized image name this compose file builds for itself.
     *
     * @param  list<array<string, mixed>>  $services
     * @param  array<string, list<?string>|string>|null  $env
     * @return list<string> lowercase
     */
    public static function imagesBuiltHere(array $services, ?array $env = null): array
    {
        $names = [];
        foreach ($services as $service) {
            if (! is_array($service) || ! isset($service['build'])) {
                continue;
            }
            $image = self::serviceImageRef($service, $env);
            if ($image !== null) {
                $names[] = strtolower($image);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * A service's `image:`, interpolated when $env is given, else only normalised.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, list<?string>|string>|null  $env
     */
    private static function serviceImageRef(array $service, ?array $env): ?string
    {
        return $env === null
            ? ImageTransfer::normalizeImageRef($service['image'] ?? null)
            : self::resolvedImageRef($service['image'] ?? null, $env);
    }

    /**
     * An `image:` as Compose runs it: `wordpress:${WORDPRESS_VERSION:-latest}`
     * interpolated against $env ({@see ComposeInterpolation} shape), then
     * normalised. Null when the value cannot be told for certain or is not a
     * reference docker accepts.
     *
     * @param  array<string, list<?string>|string>  $env
     */
    public static function resolvedImageRef(mixed $image, array $env = []): ?string
    {
        if (is_string($image) && str_contains($image, '$')) {
            $candidates = ComposeInterpolation::candidates(trim($image), $env);
            if ($candidates === null || count($candidates) !== 1) {
                return null;
            }
            $image = $candidates[0];
        }

        return ImageTransfer::normalizeImageRef($image);
    }

    /**
     * Does this project run our stock Node image against its own directory, with
     * nothing built?
     *
     * @param  array<string, mixed>  $decision
     */
    public static function isHostRunProject(array $decision): bool
    {
        return HostRunProject::isStrategy(
            is_string($decision['strategy'] ?? null) ? $decision['strategy'] : null
        );
    }

    /**
     * Is this project compiled on the host instead of into an image, either as a
     * bundled server or as a mounted project directory? No Dockerfile is written
     * and the install and build run on the host.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function isHostCompiled(array $decision): bool
    {
        return self::isStandaloneNodeOutput($decision) || self::isHostRunProject($decision);
    }

    /**
     * @param  array<string, mixed>  $decision
     */
    public static function isStandaloneNodeOutput(array $decision): bool
    {
        return StandaloneNodeServe::isStandaloneStrategy(
            is_string($decision['strategy'] ?? null) ? $decision['strategy'] : null
        );
    }

    /**
     * The `build:` value: a bare context path unless the file name, a build arg or a build cache needs the mapping form.
     *
     * @param  array<string, string>  $args
     * @param  list<string>  $cacheFrom  {@see BuildCache::cacheFrom()}
     * @return array<string, mixed>|string `.` when the file is the default one
     */
    private static function buildContext(string $dockerfile, array $args = [], array $cacheFrom = [], ?string $target = null): array|string
    {
        if ($dockerfile === 'Dockerfile' && $args === [] && $cacheFrom === [] && $target === null) {
            return '.';
        }

        $build = ['context' => '.'];
        if ($dockerfile !== 'Dockerfile') {
            $build['dockerfile'] = $dockerfile;
        }
        if ($target !== null) {
            $build['target'] = $target;
        }
        if ($args !== []) {
            $build['args'] = $args;
        }
        if ($cacheFrom !== []) {
            $build['cache_from'] = $cacheFrom;
        }

        return $build;
    }

    /** 80 is the proxy's own port; a container asking for it gets 8080. */
    private static function hostPortFor(int $port): int
    {
        return $port === 80 ? self::HTTP_HOST_PORT : $port;
    }

    /**
     * `environment`, `depends_on` and `extra_hosts`, each only when set. Extra hosts
     * pin the account's own MySQL server, whose name resolves only on the host.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    private static function optional(array $decision): array
    {
        $service = [];
        $env = ComposeValues::stringMap($decision['env'] ?? null);
        if ($env !== []) {
            $service['environment'] = $env;
        }
        $depends = ComposeValues::stringList($decision['depends_on'] ?? null);
        if ($depends !== []) {
            $service['depends_on'] = $depends;
        }
        $extraHosts = ComposeValues::stringList($decision['extra_hosts'] ?? null);
        if ($extraHosts !== []) {
            $service['extra_hosts'] = $extraHosts;
        }

        return $service;
    }

    /**
     * Give every `VOLUME` the Dockerfile declares, and every path the repository's compose service running its image
     * mounts, a named volume: anonymous ones are orphaned by a recreate, and a bind mount would hide what the image ships there.
     * A path something already mounts is left as it is; two paths folding onto one
     * slug get a volume each.
     *
     * @param  array<string, mixed>  $service
     * @param  array<string, mixed>  $decision
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    private static function withDeclaredVolumes(array $service, array $decision): array
    {
        $declared = ComposeValues::stringList($decision['dockerfile_volumes'] ?? null);
        if ($declared === []) {
            return [$service, $decision];
        }

        $mounts = ComposeValues::stringList($service['volumes'] ?? null);
        $taken = self::mountTargets($mounts);
        $volumes = is_array($decision['volumes'] ?? null) ? $decision['volumes'] : [];
        $names = GeneratedCompose::volumeNamesFor($declared);
        foreach ($declared as $path) {
            if (isset($taken[$path])) {
                continue;
            }
            $name = $names[$path];
            $mounts[] = $name.':'.$path;
            $volumes[$name] ??= null;
        }

        if ($mounts !== []) {
            $service['volumes'] = $mounts;
        }
        $decision['volumes'] = $volumes;

        return [$service, $decision];
    }

    /**
     * @param  list<string>  $mounts
     * @return array<string, true> container path => true
     */
    private static function mountTargets(array $mounts): array
    {
        $taken = [];
        foreach ($mounts as $mount) {
            $parts = explode(':', $mount);
            if (isset($parts[1])) {
                $taken[$parts[1]] = true;
            }
        }

        return $taken;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function servicesIn(string $composeYaml): array
    {
        return array_values(array_filter(self::parsedServices($composeYaml), 'is_array'));
    }

    /**
     * The `services:` map as written; empty when there is none or the YAML does not parse.
     *
     * @return array<mixed>
     */
    private static function parsedServices(string $composeYaml): array
    {
        try {
            $parsed = Yaml::parse($composeYaml);
        } catch (\Throwable) {
            return [];
        }

        return is_array($parsed) && is_array($parsed['services'] ?? null) ? $parsed['services'] : [];
    }
}
