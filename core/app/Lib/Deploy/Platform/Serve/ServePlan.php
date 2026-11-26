<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\Compose\AppRoot;
use App\Lib\Deploy\Platform\Dockerfile\NginxConfig;
use App\Lib\Deploy\Platform\PlatformManifest;
use App\Lib\Deploy\Platform\Runtime\HostRunProject;
use App\Lib\Deploy\Platform\Runtime\StandaloneNodeServe;
use App\Lib\Deploy\Platform\Strategies;

/**
 * How a host build is served, decided from what it wrote ({@see ServeResolver}): nginx over one of its folders, or the
 * process the recipe runs. The serving side is written from it, after the build.
 */
final class ServePlan
{
    /** A single-page app: a path that is no file answers with its shell, index.html unless the build names another. */
    public const SITE_SPA = 'spa';

    /** A page per route and its own 404.html, as a site generator writes. */
    public const SITE_PAGES = 'pages';

    /** A Next.js export: pages per route under its `basePath`. */
    public const SITE_NEXT_EXPORT = 'next-export';

    /** The decision's start for a build predicted to write a site that wrote a server instead. */
    public const SERVER_START_KEY = 'server_start_command';

    /** A static recipe's build that wrote a Node server is mounted and started as an Express app is. */
    public const NODE_SERVER_STRATEGY = Strategies::EXPRESS;

    /** Why a plan made before the build is served as it is. */
    public const PREDICTED = 'detection\'s prediction';

    /** Where a site is published when the recipe names no port of its own for it. */
    public const NGINX_PORT = 8080;

    /** Where a Node server listens when the recipe names no port of its own for it. */
    public const NODE_PORT = 3000;

    private function __construct(
        public readonly string $runtime,
        public readonly ?string $root,
        public readonly string $reason,
        public readonly string $site = self::SITE_SPA,
        public readonly ?string $basePath = null,
        public readonly ?string $startCommand = null,
        public readonly ?string $fallback = null,
    ) {}

    /** nginx over $root, a folder of the checkout. */
    public static function staticSite(string $root, string $reason, string $site = self::SITE_SPA, ?string $basePath = null): self
    {
        return new self(PlatformManifest::RUNTIME_NGINX, $root, $reason, $site, $basePath);
    }

    /** A single-page app over $root whose shell is $fallback, a page of $root other than index.html. */
    public static function singlePageApp(string $root, string $fallback, string $reason): self
    {
        return new self(PlatformManifest::RUNTIME_NGINX, $root, $reason, self::SITE_SPA, fallback: $fallback);
    }

    /**
     * nginx over $folder, relative to the application, for a build not yet run.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function predictedSite(array $decision, string $folder, string $site): self
    {
        return self::staticSite(BuildOutput::checkoutPath(AppRoot::relative($decision), $folder), self::PREDICTED, $site);
    }

    /** A Node server the build wrote under $root; a null $startCommand keeps the recipe's. */
    public static function node(string $root, ?string $startCommand, string $reason): self
    {
        return new self(PlatformManifest::RUNTIME_NODE, $root, $reason, startCommand: $startCommand);
    }

    /** A Node process the build left nothing else to start with: $startCommand instead of the recipe's. */
    public static function started(string $startCommand, string $reason): self
    {
        return new self(PlatformManifest::RUNTIME_NODE, null, $reason, startCommand: $startCommand);
    }

    /**
     * Served as the recipe declares, by its own runtime, from what it names.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function declared(array $decision, string $reason): self
    {
        return new self((string) ($decision['runtime'] ?? PlatformManifest::RUNTIME_NODE), null, $reason);
    }

    /**
     * The port detection's prediction is published on before the build: a framework's site on nginx's, whatever port its
     * server would have.
     *
     * @param  array<string, mixed>  $decision
     */
    public static function predictedPort(array $decision): int
    {
        $isStatic = ($decision['runtime'] ?? null) === PlatformManifest::RUNTIME_NGINX;

        return self::portFor($isStatic, $decision);
    }

    /**
     * The port this plan is published on: the recipe's own when it is served as the recipe declares, else the default of
     * what serves it, nginx's for a framework's export and Node's for a static recipe's server.
     *
     * @param  array<string, mixed>  $decision  the decision the build ran from
     */
    public function port(array $decision): int
    {
        return self::portFor($this->isStatic(), $decision);
    }

    /** @param  array<string, mixed>  $decision */
    private static function portFor(bool $isStatic, array $decision): int
    {
        $declared = (int) ($decision['port_hint'] ?? 0);
        $declaresStatic = ($decision['runtime'] ?? null) === PlatformManifest::RUNTIME_NGINX && ! isset($decision[ServeResolvers::DECISION_KEY]);
        if ($declared <= 0 || $isStatic !== $declaresStatic) {
            return $isStatic ? self::NGINX_PORT : self::NODE_PORT;
        }

        return $declared;
    }

    /** This plan, for $reason. */
    public function because(string $reason): self
    {
        return new self($this->runtime, $this->root, $reason, $this->site, $this->basePath, $this->startCommand, $this->fallback);
    }

    public function isStatic(): bool
    {
        return $this->runtime === PlatformManifest::RUNTIME_NGINX;
    }

    /**
     * The deploy log's line: what is served and why.
     *
     * @param  array<string, mixed>  $decision
     */
    public function describe(array $decision): string
    {
        if ($this->isStatic()) {
            $what = $this->site === self::SITE_SPA ? 'a single-page app' : 'a static site';

            return "Serving {$this->root}/ as {$what}: {$this->reason}";
        }
        $start = trim((string) $this->start($decision));

        return ($start === '' ? 'Running the recipe\'s process' : "Running {$start}").": {$this->reason}";
    }

    /**
     * $decision as the serving side is written from.
     *
     * @param  array<string, mixed>  $decision
     * @return array<string, mixed>
     */
    public function applyTo(array $decision): array
    {
        $decision['runtime'] = $this->runtime;
        if ($this->root !== null) {
            $decision['output_directory'] = self::underAppRoot($this->root, AppRoot::relative($decision));
        }
        if (! $this->isStatic()) {
            $decision['start_command'] = $this->start($decision);
        }
        if ($this->runtime === PlatformManifest::RUNTIME_NODE && ! self::runsNode($decision)) {
            $decision['strategy'] = self::NODE_SERVER_STRATEGY;
        }

        return $decision;
    }

    /** @param  array<string, mixed>  $decision */
    private static function runsNode(array $decision): bool
    {
        $strategy = is_string($decision['strategy'] ?? null) ? $decision['strategy'] : null;

        return HostRunProject::isNode($strategy) || StandaloneNodeServe::isStandaloneStrategy($strategy);
    }

    /** The decision names its output below the app root, as the compose and the host build read it. */
    private static function underAppRoot(string $root, string $appRoot): string
    {
        if ($appRoot === '' || ! str_starts_with($root.'/', $appRoot.'/')) {
            return $root;
        }

        return ltrim(substr($root, strlen($appRoot)), '/') ?: '.';
    }

    /** @param  array<string, mixed>  $decision */
    private function start(array $decision): ?string
    {
        return $this->startCommand ?? $decision[self::SERVER_START_KEY] ?? $decision['start_command'] ?? null;
    }

    public function nginxConfig(): string
    {
        return match ($this->site) {
            self::SITE_NEXT_EXPORT => NginxConfig::nextExport($this->basePath),
            self::SITE_PAGES => NginxConfig::generatedSite(),
            default => NginxConfig::spa($this->fallback),
        };
    }
}
