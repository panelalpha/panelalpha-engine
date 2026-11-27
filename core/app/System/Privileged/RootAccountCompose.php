<?php

namespace App\System\Privileged;

/**
 * `docker compose` of an account's stack and `docker buildx build` of its Railpack plan, one named action per operation.
 * The broker builds the client's argv from the values and runs it as the account against its own daemon, outside the
 * account's container.
 */
final class RootAccountCompose
{
    private const AREA = 'account-compose';

    private const ROOT = 'root';

    private const BUILD_PLAN = 'buildPlan';

    private const CACHE_SOURCE = 'type=registry,ref=';

    /** The compose command each action runs, for a step's label. */
    private const VERBS = [
        'up' => 'up', 'recreate' => 'up', 'upBeside' => 'up', 'stop' => 'stop', 'start' => 'start',
        'restart' => 'restart', 'down' => 'down', 'pull' => 'pull', 'build' => 'build', 'runService' => 'run',
        'create' => 'create', 'logs' => 'logs', 'logTail' => 'logs', 'validate' => 'config', 'config' => 'config',
        'services' => 'config',
    ];

    /** What the broker's sandbox starts the client with besides the request's environment. */
    private const CLIENT_PATH = '/usr/bin';

    private const CLIENT_DOCKER_HOST = 'unix:///run/docker.sock';

    public function __construct(
        private readonly string $username,
        private readonly ?ComposeStack $stack = null,
        private readonly bool $asRoot = false,
        private readonly ?string $dockerConfig = null,
    ) {}

    /** The client standing in for root in the account, with root's reach over the home's files, reading $dockerConfig. */
    public function asRoot(string $dockerConfig): self
    {
        return new self($this->username, $this->stack, true, $dockerConfig);
    }

    /** The client reading its Docker config from $dockerConfig, none when null. */
    public function withDockerConfig(?string $dockerConfig): self
    {
        return new self($this->username, $this->stack, $this->asRoot, $dockerConfig);
    }

    /**
     * The process environment the client gets with $environment (its DOCKER_CONFIG and PWD) in the account whose home is $home.
     *
     * @param  array<string, string>  $environment
     * @return array<string, string>
     */
    public function clientEnvironment(string $home, array $environment): array
    {
        return [
            ...$environment,
            'PATH' => self::CLIENT_PATH,
            'HOME' => rtrim($home, '/'),
            'USER' => $this->username,
            'LOGNAME' => $this->username,
            'DOCKER_HOST' => self::CLIENT_DOCKER_HOST,
        ];
    }

    /**
     * `up -d`, `--no-build` when $build is false and `--build` when true.
     *
     * @return list<string>
     */
    public function up(bool $removeOrphans = false, bool $forceRecreate = false, ?bool $build = null): array
    {
        return $this->compose(__FUNCTION__, [
            $removeOrphans ? 'remove-orphans' : '',
            $forceRecreate ? 'force-recreate' : '',
            match ($build) {
                null => '',
                true => 'build',
                false => 'no-build',
            },
        ]);
    }

    /**
     * `up -d --no-build --no-deps --force-recreate` of $services.
     *
     * @return list<string>
     */
    public function recreate(string ...$services): array
    {
        if ($services === []) {
            throw InvalidArgument::of('services', '');
        }

        return $this->compose(__FUNCTION__, self::operands($services));
    }

    /**
     * A second copy of $service beside the running one, under $projectName with $override layered on.
     *
     * @return list<string>
     */
    public function upBeside(string $override, string $projectName, string $service, bool $forceRecreate = false): array
    {
        return $this->compose(__FUNCTION__, [
            Arguments::path($override),
            Arguments::operand($projectName),
            $forceRecreate ? 'force-recreate' : '',
            Arguments::operand($service),
        ]);
    }

    /** @return list<string> */
    public function stop(string $service = ''): array
    {
        return $this->compose(__FUNCTION__, [self::optionalService($service)]);
    }

    /** @return list<string> */
    public function start(string $service = ''): array
    {
        return $this->compose(__FUNCTION__, [self::optionalService($service)]);
    }

    /** @return list<string> */
    public function restart(string $service = ''): array
    {
        return $this->compose(__FUNCTION__, [self::optionalService($service)]);
    }

    /** @return list<string> */
    public function down(bool $volumes = false, bool $removeOrphans = false): array
    {
        return $this->compose(__FUNCTION__, [$volumes ? 'volumes' : '', $removeOrphans ? 'remove-orphans' : '']);
    }

    /**
     * Every image, or $services' only; with $missingOnly the ones the account lacks.
     *
     * @param  list<string>  $services
     * @return list<string>
     */
    public function pull(array $services = [], bool $missingOnly = false): array
    {
        return $this->compose(__FUNCTION__, [$missingOnly ? 'missing' : '', ...self::operands($services)]);
    }

    /** @return list<string> */
    public function build(string ...$services): array
    {
        return $this->compose(__FUNCTION__, self::operands($services));
    }

    /**
     * The service's own command once, in a container removed after, without a terminal.
     *
     * @return list<string>
     */
    public function runService(string $service): array
    {
        return $this->compose(__FUNCTION__, [Arguments::operand($service)]);
    }

    /** @return list<string> */
    public function create(): array
    {
        return $this->compose(__FUNCTION__, []);
    }

    /**
     * $service's last $tail lines; $follow keeps reading, with timestamps and no prefix.
     *
     * @return list<string>
     */
    public function logs(string $service, int $tail, bool $follow = false, ?string $since = null, ?string $until = null): array
    {
        return $this->compose(__FUNCTION__, [
            Arguments::operand($service),
            self::count($tail),
            $follow ? 'follow' : '',
            self::singleLine($since ?? ''),
            self::singleLine($until ?? ''),
        ]);
    }

    /**
     * Every service's last $tail lines, timestamped.
     *
     * @return list<string>
     */
    public function logTail(int $tail): array
    {
        return $this->compose(__FUNCTION__, [self::count($tail)]);
    }

    /**
     * `config --quiet`: whether compose reads the files.
     *
     * @return list<string>
     */
    public function validate(): array
    {
        return $this->compose(__FUNCTION__, []);
    }

    /**
     * `config --format json`.
     *
     * @return list<string>
     */
    public function config(): array
    {
        return $this->compose(__FUNCTION__, []);
    }

    /**
     * Every service of every profile, one a line.
     *
     * @return list<string>
     */
    public function services(): array
    {
        return $this->compose(__FUNCTION__, []);
    }

    /**
     * `docker buildx build` of Railpack's $plan in $directory, through the $frontend syntax image, into $image.
     *
     * @param  list<string>  $cacheFrom  `type=registry,ref=<image>` caches it imports
     * @return list<string>
     */
    public function buildPlan(string $directory, string $frontend, array $cacheFrom, string $plan, string $image): array
    {
        $sources = array_map(self::cacheSource(...), $cacheFrom);

        return Root::action(self::AREA, self::BUILD_PLAN, [
            Arguments::username($this->username),
            $this->dockerConfig === null ? '' : Arguments::path($this->dockerConfig),
            Arguments::path($directory),
            Arguments::image($frontend),
            (string) count($sources), ...$sources,
            Arguments::path($plan),
            Arguments::image($image),
        ]);
    }

    /** @param  array<int, string>  $argv */
    public static function isRequest(array $argv): bool
    {
        return str_starts_with((string) Root::askedAction($argv), self::AREA.'.');
    }

    /**
     * The client command a request runs, as a step names it.
     *
     * @param  array<int, string>  $argv
     */
    public static function labelOf(array $argv): string
    {
        $action = substr((string) Root::askedAction($argv), strlen(self::AREA) + 1);

        return $action === self::BUILD_PLAN ? 'docker buildx build' : 'docker compose '.(self::VERBS[$action] ?? $action);
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function compose(string $action, array $values): array
    {
        if ($this->stack === null) {
            throw InvalidArgument::of('compose stack', $action);
        }

        return Root::action(self::AREA, $action, [
            Arguments::username($this->username),
            $this->asRoot ? self::ROOT : '',
            $this->dockerConfig === null ? '' : Arguments::path($this->dockerConfig),
            ...$this->stack->values(),
            ...$values,
        ]);
    }

    /**
     * @param  array<int, string>  $services
     * @return list<string>
     */
    private static function operands(array $services): array
    {
        return array_map(Arguments::operand(...), array_values($services));
    }

    private static function optionalService(string $service): string
    {
        return $service === '' ? '' : Arguments::operand($service);
    }

    private static function count(int $count): string
    {
        if ($count < 0) {
            throw InvalidArgument::of('count', (string) $count);
        }

        return (string) $count;
    }

    private static function singleLine(string $value): string
    {
        if (preg_match('~[\x00\n\r]~', $value) === 1) {
            throw InvalidArgument::of('value', $value);
        }

        return $value;
    }

    private static function cacheSource(string $source): string
    {
        if (! str_starts_with($source, self::CACHE_SOURCE)) {
            throw InvalidArgument::of('cache source', $source);
        }
        Arguments::image(substr($source, strlen(self::CACHE_SOURCE)));

        return $source;
    }
}
