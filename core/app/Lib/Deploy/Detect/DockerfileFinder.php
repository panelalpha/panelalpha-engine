<?php

namespace App\Lib\Deploy\Detect;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Compose\ComposeFileInspector;
use App\Lib\Deploy\Platform\Dockerfile\BuildContextIgnore;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Port\InternalPorts;
use Generator;

/**
 * The Dockerfile a repository ships, if it ships one the engine can build. A
 * Dockerfile that maps the host UID, or starts a checkout file it never copies
 * in, is a development file, not a candidate.
 */
final class DockerfileFinder
{
    /**
     * Production Dockerfiles that live next to the app, not at the repository root (Flipt's release build is
     * `build/Dockerfile`, beside a root Dockerfile.dev). Sail and devcontainer paths are absent.
     *
     * @var list<string>
     */
    public const NESTED_CANDIDATES = [
        'docker/Dockerfile',
        'scripts/docker/Dockerfile',
        'build/Dockerfile',
    ];

    private const ROOT_NAME = 'Dockerfile';

    /**
     * `Containerfile` is the same file under Podman's name, taken with `-f`.
     * A plain `Dockerfile` is yielded first, so it wins when both exist.
     */
    private const NAME_PATTERN = '/^(?:Dockerfile|Containerfile)(\..+)?$/';

    /** A whole `EXPOSE` line: every port on it, `3000/tcp` forms included. */
    private const EXPOSE_LINE_PATTERN = '/^[ \t]*EXPOSE[ \t]+(.+)$/mi';

    private const PORT_TOKEN_PATTERN = '/\b(\d{1,5})(?:\/(tcp|udp))?\b/i';

    /**
     * Ports a web server is conventionally exposed on, which a health check of another port does not outrank.
     *
     * @var list<int>
     */
    private const CONVENTIONAL_WEB_PORTS = [80, 443, 3000, 5000, 8000, 8080, 8443];

    /** A `HEALTHCHECK` line, after continuations have been joined. */
    private const HEALTHCHECK_LINE_PATTERN = '/^[ \t]*HEALTHCHECK[ \t]+(.+)$/mi';

    /** The port of an HTTP URL on the container's own loopback, as a health check probes it. */
    private const LOOPBACK_HTTP_PORT_PATTERN = '#\bhttps?://(?:localhost|127\.0\.0\.1|0\.0\.0\.0|\[::1\]):(\d{1,5})\b#i';

    /** A whole `COPY` or `ADD` line, after continuations have been joined. */
    private const COPY_LINE_PATTERN = '/^[ \t]*(?:COPY|ADD)[ \t]+(.+)$/mi';

    /** A whole `ENTRYPOINT` or `CMD` line, after continuations have been joined. */
    private const START_LINE_PATTERN = '/^[ \t]*(ENTRYPOINT|CMD)[ \t]+(.+)$/mi';

    /** A command of a `RUN` line that puts files already in the image at another path. */
    private const MOVES_FILES = '/(?:^[ \t]*RUN[ \t]+(?:--\S+[ \t]+)*|&&|\|\||;)[ \t]*(?:(?:\w+[ \t]+)?(?:cp|mv|ln|rsync)|install)[ \t]/i';

    /** A `FROM` line: the base it starts from, and the stage name it gives, if any. */
    public const FROM_LINE_PATTERN = '/^\s*FROM\s+(?:--\S+\s+)*(\S+)(?:\s+AS\s+(\S+))?\s*$/i';

    /**
     * @param  array<string, true>  $files  lowercase basename => true
     */
    public function __construct(private readonly string $projectDir, private readonly array $files) {}

    /**
     * @param  array<string, true>  $files  lowercase basename => true
     */
    public static function find(string $projectDir, array $files): ?string
    {
        return (new self($projectDir, $files))->first();
    }

    public function first(): ?string
    {
        foreach ($this->candidates() as $relative) {
            if ($this->isUsable($relative)) {
                return $relative;
            }
        }

        return null;
    }

    /** The first port a Dockerfile declares it listens on, best first. */
    public static function exposedPort(string $dockerfilePath): ?int
    {
        $contents = is_file($dockerfilePath) ? AccountHomeRead::contents($dockerfilePath) : null;

        return is_string($contents) ? self::exposedPortIn($contents) : null;
    }

    /**
     * The first `EXPOSE`d port, in written order, that could be a web front door (a `/udp` one cannot serve HTTP), unless
     * it is no conventional web port and the image's own `HEALTHCHECK` probes another exposed one over HTTP; else the
     * first port found, so a Dockerfile exposing only 22 still reports something.
     */
    public static function exposedPortIn(string $contents): ?int
    {
        $contents = self::servedStage($contents);
        $declared = self::exposedDeclarations($contents);
        if ($declared === []) {
            return null;
        }

        $first = self::firstWebCandidate($declared);
        $probed = self::healthCheckedPort($contents);
        if ($probed !== null && ! in_array($first, self::CONVENTIONAL_WEB_PORTS, true)
            && (in_array([$probed, 'tcp'], $declared, true) || in_array([$probed, ''], $declared, true))
        ) {
            return $probed;
        }

        return $first ?? $declared[0][0];
    }

    /** @param  list<array{0: int, 1: string}>  $declared */
    private static function firstWebCandidate(array $declared): ?int
    {
        foreach ($declared as [$port, $protocol]) {
            if ($protocol !== 'udp' && InternalPorts::isWebCandidate($port)) {
                return $port;
            }
        }

        return null;
    }

    /**
     * The stage the deploy builds ({@see DockerfileStages::builtStageText()}) when it declares a port of its own, else
     * the whole file: a build stage's `EXPOSE 3000` is not the port of a final nginx stage exposing 80.
     */
    private static function servedStage(string $contents): string
    {
        $stage = DockerfileStages::builtStageText($contents);

        return $stage !== $contents && self::exposedDeclarations($stage) !== [] ? $stage : $contents;
    }

    /** The port the last `HEALTHCHECK` fetches an HTTP URL from on the container's loopback; null when it does not. */
    private static function healthCheckedPort(string $contents): ?int
    {
        $joined = preg_replace('/\\\\\r?\n/', ' ', $contents) ?? $contents;
        if (preg_match_all(self::HEALTHCHECK_LINE_PATTERN, $joined, $lines) === 0) {
            return null;
        }
        $line = self::substitute((string) end($lines[1]), self::declaredValues($contents));
        if (preg_match(self::LOOPBACK_HTTP_PORT_PATTERN, $line, $m) !== 1) {
            return null;
        }
        $port = (int) $m[1];

        return $port > 0 && $port <= 65535 ? $port : null;
    }

    /**
     * Every TCP port the `EXPOSE` lines declare, in written order.
     *
     * @return list<int>
     */
    public static function exposedPortsIn(string $contents): array
    {
        $ports = [];
        foreach (self::exposedDeclarations($contents) as [$port, $protocol]) {
            if ($protocol !== 'udp') {
                $ports[$port] = true;
            }
        }

        return array_keys($ports);
    }

    /**
     * `EXPOSE ${PORT}` after `ENV PORT=8080` states a port as plainly as a literal; a name the file never defines is skipped.
     *
     * @return list<array{0: int, 1: string}> port and lowercased protocol ('' when unstated)
     */
    private static function exposedDeclarations(string $contents): array
    {
        if (preg_match_all(self::EXPOSE_LINE_PATTERN, $contents, $lines) === 0) {
            return [];
        }

        $declared = self::declaredValues($contents);

        $ports = [];
        foreach ($lines[1] as $line) {
            $line = self::substitute($line, $declared);
            if (preg_match_all(self::PORT_TOKEN_PATTERN, $line, $tokens, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($tokens as $token) {
                $port = (int) $token[1];
                if ($port > 0 && $port <= 65535) {
                    $ports[] = [$port, strtolower($token[2] ?? '')];
                }
            }
        }

        return $ports;
    }

    /**
     * Every `ENV`/`ARG` value the file assigns, later assignments winning, the old `ENV NAME value` form included.
     * Continuations are joined first: a multi-line `ENV` is one instruction.
     *
     * @return array<string, string>
     */
    private static function declaredValues(string $contents): array
    {
        $joined = preg_replace('/\\\\\r?\n/', ' ', $contents) ?? $contents;
        if (preg_match_all('/^[ \t]*(?:ENV|ARG)[ \t]+(.+)$/mi', $joined, $lines) === 0) {
            return [];
        }

        $values = [];
        foreach ($lines[1] as $line) {
            $pattern = '/([A-Za-z_][A-Za-z0-9_]*)=("[^"]*"|\'[^\']*\'|\S+)/';
            if (preg_match_all($pattern, $line, $pairs, PREG_SET_ORDER) === 0) {
                if (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)[ \t]+(\S.*)$/', $line, $single) === 1) {
                    $values[$single[1]] = trim($single[2], "\"'");
                }

                continue;
            }
            foreach ($pairs as $pair) {
                $values[$pair[1]] = trim($pair[2], "\"'");
            }
        }

        return $values;
    }

    /**
     * `$PORT` and `${PORT}` replaced by what the file assigned them. A name
     * the file never defines is left unresolved, not emptied.
     *
     * @param  array<string, string>  $values
     */
    private static function substitute(string $line, array $values): string
    {
        return preg_replace_callback(
            '/\$\{?([A-Za-z_][A-Za-z0-9_]*)\}?/',
            static fn (array $m): string => $values[$m[1]] ?? $m[0],
            $line
        ) ?? $line;
    }

    /** `VOLUME /data` or `VOLUME ["/data", "/config"]`. */
    private const VOLUME_LINE_PATTERN = '/^[ \t]*VOLUME[ \t]+(.+)$/mi';

    /**
     * The container paths a Dockerfile declares as volumes, a build-arg path left out rather than guessed at. Unnamed by
     * compose, each is an anonymous volume: not backed up, orphaned on recreate, and Vaultwarden will not start on one.
     *
     * @return list<string> absolute container paths, in the order declared
     */
    public static function declaredVolumesIn(string $contents): array
    {
        if (preg_match_all(self::VOLUME_LINE_PATTERN, $contents, $lines) === 0) {
            return [];
        }

        $paths = [];
        foreach ($lines[1] as $line) {
            $line = trim($line);
            $decoded = str_starts_with($line, '[') ? json_decode($line, true) : null;
            $tokens = is_array($decoded) ? $decoded : preg_split('/\s+/', $line);
            foreach ($tokens ?: [] as $token) {
                $path = trim((string) $token, " \t\"'");
                if (str_starts_with($path, '/') && ! str_contains($path, '$')) {
                    $paths[$path] = true;
                }
            }
        }

        return array_keys($paths);
    }

    /**
     * Suffixes naming a Dockerfile not meant to run the application in production (a coverage build is an instrumented
     * binary), ranked below NESTED_CANDIDATES: `docker/Dockerfile` is a likelier production build than `Dockerfile.dev`.
     *
     * @var list<string>
     */
    private const DEMOTED_VARIANTS = [
        'dev', 'develop', 'development', 'local', 'test', 'tests', 'ci',
        'builder', 'build', 'client', 'dispatcher', 'heroku', 'example', 'sample',
        'coverage',
    ];

    /**
     * Suffixes that say "this is the one to ship", ranked above every other variant so they beat whatever the directory
     * listing happens to return first.
     *
     * @var list<string>
     */
    private const PREFERRED_VARIANTS = ['prod', 'production', 'release', 'stable'];

    /**
     * Paths that might be a Dockerfile, best first: root `Dockerfile` (or `Containerfile`), PREFERRED_VARIANTS, unmarked
     * variants, NESTED_CANDIDATES, DEMOTED_VARIANTS.
     *
     * @return Generator<string>
     */
    private function candidates(): Generator
    {
        $names = $this->namesOnDisk();
        [$preferred, $neutral, $demoted] = self::rankedVariants(array_keys($names));

        yield from $this->plainNames($names);
        yield from $preferred;
        yield from $neutral;
        yield from self::NESTED_CANDIDATES;
        yield from $demoted;
    }

    /**
     * The listing's variant names and every Dockerfile-shaped name on disk: the listing is lowercased, and `Dockerfile.prod`
     * has to be opened under the case it was written in.
     *
     * @return array<string, true>
     */
    private function namesOnDisk(): array
    {
        $names = [];
        foreach (array_keys($this->files) as $name) {
            if (str_starts_with((string) $name, 'dockerfile.') && ! self::isNeverADockerfile((string) $name)) {
                $names[(string) $name] = true;
            }
        }
        foreach (ProjectContext::entries($this->projectDir) as $entry) {
            if (preg_match(self::NAME_PATTERN, $entry) === 1 && ! self::isNeverADockerfile($entry)) {
                $names[$entry] = true;
            }
        }

        return $names;
    }

    /**
     * A `<Dockerfile>.dockerignore` (the engine's own, or one the project keeps beside its Dockerfile) or another file
     * the engine writes into the checkout: Dockerfile-shaped names that never hold a build.
     */
    public static function isNeverADockerfile(string $name): bool
    {
        $name = strtolower($name);

        return str_ends_with($name, BuildContextIgnore::SUFFIX)
            || in_array($name, array_map(strtolower(...), EngineArtifacts::reservedNames()), true);
    }

    /**
     * `Dockerfile` from the listing or from disk (a caller with no listing, PortsReport, passes []), then `Containerfile`.
     *
     * @param  array<string, true>  $names
     * @return list<string>
     */
    private function plainNames(array $names): array
    {
        $plain = [];
        if (isset($this->files[strtolower(self::ROOT_NAME)]) || isset($names[self::ROOT_NAME])) {
            $plain[] = self::ROOT_NAME;
        }
        foreach (array_keys($names) as $name) {
            $suffix = (string) strstr((string) $name, '.');
            if ($suffix === '' && strcasecmp((string) $name, self::ROOT_NAME) !== 0) {
                $plain[] = (string) $name;
            }
        }

        return $plain;
    }

    /**
     * Suffixed names as preferred, unmarked and demoted. Every part of a multi-part suffix counts (`server.production` is
     * preferred, `server.dev` demoted), and a part in both lists demotes: `Dockerfile.prod.test` is still a test file.
     *
     * @param  list<string>  $names
     * @return array{0: list<string>, 1: list<string>, 2: list<string>}
     */
    private static function rankedVariants(array $names): array
    {
        $preferred = [];
        $neutral = [];
        $demoted = [];
        foreach ($names as $name) {
            $suffix = (string) strstr((string) $name, '.');
            if ($suffix === '') {
                continue;
            }

            $parts = array_filter(explode('.', strtolower(ltrim($suffix, '.'))));
            if (array_intersect($parts, self::DEMOTED_VARIANTS) !== []) {
                $demoted[] = (string) $name;
            } elseif (array_intersect($parts, self::PREFERRED_VARIANTS) !== []) {
                $preferred[] = (string) $name;
            } else {
                $neutral[] = (string) $name;
            }
        }

        return [$preferred, $neutral, $demoted];
    }

    /**
     * The one `<name>.dockerfile` at the root (otobo's `otobo.web.dockerfile`), less DEMOTED_VARIANTS; of several, the one
     * a PREFERRED_VARIANTS word marks, else none, since picking would be a guess.
     */
    public static function findNamed(string $projectDir): ?string
    {
        $finder = new self($projectDir, []);
        $usable = [];
        $preferred = [];
        foreach (ProjectContext::entries($projectDir) as $entry) {
            if (preg_match('/^(.+)\.(?:dockerfile|containerfile)$/i', $entry, $m) !== 1
                || preg_match(self::NAME_PATTERN, $entry) === 1
                || self::isNeverADockerfile($entry)
                || ! $finder->isUsable($entry)
            ) {
                continue;
            }
            $parts = array_filter(preg_split('/[._-]+/', strtolower($m[1])) ?: []);
            if (array_intersect($parts, self::DEMOTED_VARIANTS) !== []) {
                continue;
            }
            $usable[] = $entry;
            if (array_intersect($parts, self::PREFERRED_VARIANTS) !== []) {
                $preferred[] = $entry;
            }
        }

        if (count($usable) === 1) {
            return $usable[0];
        }

        return count($preferred) === 1 ? $preferred[0] : null;
    }

    /**
     * A `COPY`/`ADD` source the build context lacks (a gitignored CI binary fails late as `failed to compute cache key`). An
     * assigned default is read as that default, since nothing passes another; any other variable counts by its literal prefix.
     * Only a stage a plain `docker build` runs is checked: a stage kept for a release target that copies a CI artifact never
     * runs, and rejecting the Dockerfile for it sent the project to a strategy that cannot build it ({@see builtStages()}).
     */
    public static function missingContextSource(string $contents, string $contextDir): ?string
    {
        $declared = self::declaredValues($contents);
        $stages = self::builtStages($contents);
        foreach (self::copyInstructions($contents) as $instruction) {
            if (! isset($stages[$instruction['stage']])) {
                continue;
            }
            foreach ($instruction['sources'] as $source) {
                $required = self::literalPrefix(self::withPlatformArgs(self::substitute($source, $declared)));
                if ($required === null) {
                    continue;
                }
                if (! file_exists(rtrim($contextDir, '/').'/'.$required)) {
                    return $source;
                }
            }
        }

        return null;
    }

    /**
     * The file an image starts with when only a bind of the checkout can provide it: its ENTRYPOINT (or CMD) runs
     * `./<file>`, or `<WORKDIR>/<file>`, that the checkout has, yet nothing in the Dockerfile puts it there. The base is a
     * plain language or OS image, no `COPY`/`ADD` can produce it ({@see copyMayProvide()}), nothing clones, and no other
     * instruction names it. Such a dev image copies at most a lockfile to
     * install dependencies; compose mounts `.:/app` over WORKDIR for the rest. Built alone it fails at running:
     * ifmeorg/ifme `exec: "./docker-entrypoint.sh": no such file`, DeepInsight-AI/DeepBI and openaustralia/morph
     * `exec: "/app/bin/docker-entrypoint": no such file`. Anything not certain keeps the Dockerfile.
     */
    public static function uncopiedStartFile(string $contents, string $contextDir): ?string
    {
        $instructions = self::withoutHeredocBodies($contents);
        if (preg_match('/\bgit\s+clone\b/i', $instructions) === 1) {
            return null;
        }
        $joined = preg_replace('/\\\\[ \t]*\r?\n/', ' ', $instructions) ?? $instructions;
        $lines = preg_split('/\r?\n/', $joined) ?: [];
        $declared = self::declaredValues($contents);
        $start = self::startArgv($contents)[0] ?? '';
        $workdir = array_reduce($lines, static fn (?string $dir, string $line): ?string => self::workdirAfter($line, $dir, $declared));
        $relative = self::checkoutPathOf($start, $workdir);
        if ($relative === null || ! is_file(rtrim($contextDir, '/').'/'.$relative) || self::baseImageMayCarryFiles($contents, $declared)) {
            return null;
        }

        return self::instructionsMayProvide($lines, $relative, $workdir, $contextDir, $declared) ? null : $start;
    }

    /**
     * Whether any instruction could put checkout file `$relative` into the final `$workdir`: a `COPY`/`ADD`, a `RUN` that
     * moves a directory copied in before, or any other line naming the file.
     *
     * @param  list<string>  $lines
     * @param  array<string, string>  $declared
     */
    private static function instructionsMayProvide(array $lines, string $relative, ?string $workdir, string $contextDir, array $declared): bool
    {
        $current = null;
        $holdsDirectory = false;
        foreach ($lines as $line) {
            $current = self::workdirAfter($line, $current, $declared);
            if (preg_match('/^[ \t]*(COPY|ADD)[ \t]+(.+)$/i', $line, $copy) === 1) {
                $sources = self::contextSources(strtoupper($copy[1]) === 'ADD', trim($copy[2]), $declared);
                if ($sources === null || self::copyMayProvide($sources, $relative, $current, $workdir, $contextDir)) {
                    return true;
                }
                $holdsDirectory = $holdsDirectory || self::namesDirectory($sources['paths'], $contextDir);
            } elseif (preg_match(self::START_LINE_PATTERN, $line) !== 1
                && (str_contains($line, $relative) || ($holdsDirectory && preg_match(self::MOVES_FILES, $line) === 1))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the image the last stage starts from may hold an application of its own, through any stage it is built on.
     *
     * @param  array<string, string>  $declared
     */
    private static function baseImageMayCarryFiles(string $contents, array $declared): bool
    {
        [$names, $references] = self::stageGraph($contents);
        $index = array_key_last($names);
        while ($index !== null) {
            $base = self::substitute($references[$index][0], $declared);
            $earlier = self::stageIndex(array_slice($names, 0, $index), $base);
            if ($earlier === null) {
                return ! PlainBaseImage::is($base);
            }
            $index = $earlier;
        }

        return true;
    }

    /**
     * The checkout path a start file names: `./bin/run` as `bin/run`, and `/app/bin/run` under `WORKDIR /app` the same.
     * Anything else (another absolute path, a bare name looked up in PATH, a variable, a glob, `..`) is null.
     */
    private static function checkoutPathOf(string $start, ?string $workdir): ?string
    {
        if (preg_match('#^\./(.+)$#', $start, $m) === 1) {
            $relative = $m[1];
        } elseif ($workdir !== null && $workdir !== '/' && str_starts_with($start, $workdir.'/')) {
            $relative = substr($start, strlen($workdir) + 1);
        } else {
            return null;
        }
        $relative = implode('/', array_filter(explode('/', $relative), static fn (string $s): bool => $s !== '' && $s !== '.'));
        if ($relative === '' || strpbrk($relative, '$*?[') !== false || preg_match('#(?:^|/)\.\.(?:/|$)#', $relative) === 1) {
            return null;
        }

        return $relative;
    }

    /**
     * The WORKDIR in force after $line, given the one before it; null when it is not known: none was set since the last
     * `FROM`, or it holds a variable the file does not define.
     *
     * @param  array<string, string>  $declared
     */
    private static function workdirAfter(string $line, ?string $before, array $declared): ?string
    {
        if (preg_match(self::FROM_LINE_PATTERN, $line) === 1) {
            return null;
        }
        if (preg_match('/^[ \t]*WORKDIR[ \t]+(.+)$/i', $line, $m) !== 1) {
            return $before;
        }

        return self::imagePath(trim(self::substitute(trim($m[1]), $declared), "\"' \t"), $before);
    }

    /** $path in the image, joined onto $workdir when relative, as Docker cleans it; null when that is not known. */
    private static function imagePath(string $path, ?string $workdir): ?string
    {
        if ($path === '' || str_contains($path, '$') || ($workdir === null && ! str_starts_with($path, '/'))) {
            return null;
        }
        $segments = [];
        foreach (explode('/', str_starts_with($path, '/') ? $path : $workdir.'/'.$path) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return '/'.implode('/', $segments);
    }

    /**
     * What a `COPY`/`ADD` reads from the build context, as clean literal paths, and where it writes them. Null when that is
     * not all of it or not certain: the whole context, a glob or an undefined variable, another stage or image, a URL, a
     * local archive `ADD` unpacks, a heredoc that writes a file of its own, or `--parents`.
     *
     * @param  array<string, string>  $declared
     * @return array{paths: list<string>, destination: string}|null
     */
    private static function contextSources(bool $add, string $arguments, array $declared): ?array
    {
        $argv = self::instructionArgv($arguments);
        if (preg_grep('/^--(?:from=|parents\b)/i', $argv) !== []) {
            return null;
        }
        $words = array_values(array_filter($argv, static fn (string $a): bool => ! str_starts_with($a, '--')));
        $destination = self::substitute((string) array_pop($words), $declared);
        $paths = [];
        foreach ($words as $source) {
            $archive = $add && preg_match('/\.(?:tar|tgz|tbz2?|txz|tar\.(?:gz|bz2|xz|zst))$/i', $source) === 1;
            $source = self::withPlatformArgs(self::substitute($source, $declared));
            $path = strpbrk($source, '$*?[') === false ? self::literalPrefix($source) : null;
            if ($archive || $path === null || str_starts_with($source, '<<') || self::isRemote($source)) {
                return null;
            }
            $paths[] = $path;
        }

        return ['paths' => $paths, 'destination' => $destination];
    }

    /**
     * Whether a `COPY`/`ADD` run in $current could put checkout file $relative at $relative under the final $workdir: it
     * reads that file or a directory above it, or its destination and what it reads make up that path. A directory's contents
     * go into the destination, a file goes to it or into it. With either place unknown, a directory or a file of that name could.
     *
     * @param  array{paths: list<string>, destination: string}  $copy
     */
    private static function copyMayProvide(array $copy, string $relative, ?string $current, ?string $workdir, string $contextDir): bool
    {
        $target = self::imagePath($relative, $workdir);
        $destination = self::imagePath($copy['destination'], $current);
        foreach ($copy['paths'] as $path) {
            if ($path === $relative || str_starts_with($relative, $path.'/')) {
                return true;
            }
            $isDirectory = self::namesDirectory([$path], $contextDir);
            if ($target === null || $destination === null) {
                if ($isDirectory || in_array(basename($relative), [basename($path), basename($copy['destination'])], true)) {
                    return true;
                }

                continue;
            }
            $into = rtrim($destination, '/').'/';
            if ($isDirectory
                ? str_starts_with($target, $into) && file_exists(rtrim($contextDir, '/').'/'.$path.'/'.substr($target, strlen($into)))
                : in_array($target, [$destination, $into.basename($path)], true)
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param  list<string>  $paths  relative to the build context */
    private static function namesDirectory(array $paths, string $contextDir): bool
    {
        foreach ($paths as $path) {
            if (is_dir(rtrim($contextDir, '/').'/'.$path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the stage the deploy builds ends in a `CMD` that only asks the program for its help: ecoron/SerpScrap's
     * `ENTRYPOINT ["serpscrap"]` with `CMD ["--help"]`, or `CMD ["serpscrap", "--help"]` with no ENTRYPOINT. Such an
     * image prints its usage and exits, so its own CMD is no start command; a stage with no CMD of its own may inherit
     * a working one from its base, and is not this.
     */
    public static function cmdOnlyAsksForHelp(string $contents): bool
    {
        $last = self::lastStartLines(DockerfileStages::builtStageText($contents));
        if ($last['CMD'] === null) {
            return false;
        }
        $argv = self::instructionArgv($last['CMD']);
        if ($last['ENTRYPOINT'] === null && ! self::hasEntrypoint($contents)) {
            array_shift($argv);
        }
        $help = ['--help', '-help', '-h', 'help', '--usage', 'usage'];

        return $argv !== [] && array_diff(array_map('strtolower', $argv), $help) === [];
    }

    /** Whether any stage of the file sets an `ENTRYPOINT`, which a later stage built `FROM` it inherits. */
    private static function hasEntrypoint(string $contents): bool
    {
        return self::lastStartLines($contents)['ENTRYPOINT'] !== null;
    }

    /**
     * The last `ENTRYPOINT` and the last `CMD` line's arguments as written, continuations joined, heredocs left out.
     *
     * @return array{ENTRYPOINT: ?string, CMD: ?string}
     */
    private static function lastStartLines(string $contents): array
    {
        $joined = preg_replace('/\\\\[ \t]*\r?\n/', ' ', self::withoutHeredocBodies($contents)) ?? $contents;
        $last = ['ENTRYPOINT' => null, 'CMD' => null];
        if (preg_match_all(self::START_LINE_PATTERN, $joined, $lines, PREG_SET_ORDER) > 0) {
            foreach ($lines as $line) {
                $last[strtoupper($line[1])] = trim($line[2]);
            }
        }

        return $last;
    }

    /**
     * What the image runs first: the last `ENTRYPOINT`, else the last `CMD`.
     *
     * @return list<string>
     */
    private static function startArgv(string $contents): array
    {
        $last = self::lastStartLines($contents);
        $line = $last['ENTRYPOINT'] ?? $last['CMD'];

        return $line === null ? [] : self::instructionArgv($line);
    }

    /**
     * The sources of every `COPY`/`ADD` that reads from the build context, continuations joined, with the index of the
     * stage that runs it: not a `--from` stage, not the destination (the last argument), not a `<<EOF` heredoc's inline
     * content.
     *
     * @return Generator<array{stage: int, sources: list<string>}>
     */
    private static function copyInstructions(string $contents): Generator
    {
        $joined = preg_replace('/\\\\[ \t]*\r?\n/', ' ', self::withoutHeredocBodies($contents)) ?? $contents;

        $stage = -1;
        foreach (preg_split('/\r?\n/', $joined) ?: [] as $line) {
            if (preg_match(self::FROM_LINE_PATTERN, $line) === 1) {
                $stage++;

                continue;
            }
            if ($stage < 0 || preg_match(self::COPY_LINE_PATTERN, $line, $copy) !== 1) {
                continue;
            }

            $argv = self::instructionArgv(trim($copy[1]));
            $flags = array_filter($argv, static fn (string $a): bool => str_starts_with($a, '--'));
            foreach ($flags as $flag) {
                if (str_starts_with(strtolower($flag), '--from=')) {
                    continue 2;
                }
            }

            $paths = array_values(array_filter($argv, static fn (string $a): bool => ! str_starts_with($a, '--')));
            array_pop($paths);
            if ($paths === []) {
                continue;
            }

            $sources = array_values(array_filter(
                $paths,
                static fn (string $p): bool => ! self::isRemote($p) && ! str_starts_with($p, '<<')
            ));
            if ($sources !== []) {
                yield ['stage' => $stage, 'sources' => $sources];
            }
        }
    }

    /**
     * The stages a plain `docker build` runs, by index: the last one, and every stage it takes a base image or a
     * `COPY --from` layer from, transitively. The other stages of a multi-stage file are targets of their own — a
     * `release` stage that packages a CI artifact, built with `--target release` and never by a deploy — so their
     * context sources are not this build's, and a checkout without them is not evidence the file cannot be built.
     *
     * @return array<int, true>
     */
    private static function builtStages(string $contents): array
    {
        [$names, $references] = self::stageGraph($contents);
        $last = array_key_last($names);
        if ($last === null) {
            return [];
        }

        $built = [];
        $queue = [$last];
        while ($queue !== []) {
            $index = array_pop($queue);
            if (isset($built[$index])) {
                continue;
            }
            $built[$index] = true;
            foreach ($references[$index] as $reference) {
                $from = self::stageIndex($names, $reference);
                if ($from !== null && ! isset($built[$from])) {
                    $queue[] = $from;
                }
            }
        }

        return $built;
    }

    /**
     * Each stage's name, and what it reads: its `FROM` base and every `COPY`/`ADD` `--from` reference, resolved later.
     *
     * @return array{0: array<int, ?string>, 1: array<int, list<string>>}
     */
    private static function stageGraph(string $contents): array
    {
        $joined = preg_replace('/\\\\[ \t]*\r?\n/', ' ', self::withoutHeredocBodies($contents)) ?? $contents;

        $names = [];
        $references = [];
        foreach (preg_split('/\r?\n/', $joined) ?: [] as $line) {
            if (preg_match(self::FROM_LINE_PATTERN, $line, $from) === 1) {
                $names[] = $from[2] ?? null;
                $references[] = [$from[1]];

                continue;
            }
            if ($names === [] || preg_match(self::COPY_LINE_PATTERN, $line, $copy) !== 1) {
                continue;
            }
            foreach (self::fromReferences(trim($copy[1])) as $reference) {
                $references[array_key_last($names)][] = $reference;
            }
        }

        return [$names, $references];
    }

    /**
     * The `--from=` targets of a `COPY`/`ADD` line: a stage name, or its index.
     *
     * @return list<string>
     */
    private static function fromReferences(string $line): array
    {
        $references = [];
        foreach (self::instructionArgv($line) as $argument) {
            if (stripos($argument, '--from=') === 0) {
                $references[] = substr($argument, strlen('--from='));
            }
        }

        return $references;
    }

    /**
     * A stage reference resolved to its index: a number counts from the top, a name matches regardless of case.
     *
     * @param  array<int, ?string>  $names
     */
    private static function stageIndex(array $names, string $reference): ?int
    {
        $reference = trim($reference);
        if ($reference === '') {
            return null;
        }
        if (preg_match('/^\d+$/', $reference) === 1) {
            $index = (int) $reference;

            return array_key_exists($index, $names) ? $index : null;
        }
        foreach ($names as $index => $name) {
            if ($name !== null && strcasecmp($name, $reference) === 0) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Drops BuildKit heredoc bodies (`<<EOF` ... `EOF`), so a script's own
     * `COPY`/`ADD` lines are not read as instructions.
     */
    public static function withoutHeredocBodies(string $contents): string
    {
        $out = [];
        $pending = [];
        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            if ($pending !== []) {
                if (trim($line) === $pending[0]) {
                    array_shift($pending);
                }

                continue;
            }
            $out[] = $line;
            if (preg_match_all('/<<-?(["\']?)([A-Za-z_][A-Za-z0-9_]*)\1/', $line, $m) > 0) {
                $pending = $m[2];
            }
        }

        return implode("\n", $out);
    }

    /**
     * An instruction's arguments, JSON-array form included.
     *
     * @return list<string>
     */
    private static function instructionArgv(string $line): array
    {
        $bracket = strpos($line, '[');
        if ($bracket !== false && trim(substr($line, 0, $bracket)) === '') {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                return array_values(array_map(static fn (mixed $v): string => (string) $v, $decoded));
            }
        }

        $argv = preg_split('/\s+/', $line) ?: [];

        return array_values(array_filter(array_map(
            static fn (string $a): string => trim($a, "\"'"),
            $argv
        ), static fn (string $a): bool => $a !== ''));
    }

    private static function isRemote(string $path): bool
    {
        return (bool) preg_match('#^(?:https?://|git@|[a-z]+://)#i', $path);
    }

    /**
     * The certain part of a source path, cleaned as Docker cleans it (only whole `.` segments go: `ltrim` would eat `.env`),
     * or null: `build/app-${TARGETOS}` as far as `build/`; `${DIR}/app`, or a `..` segment escaping the context, not at all.
     */
    private static function literalPrefix(string $source): ?string
    {
        $segments = array_filter(explode('/', $source), static fn (string $s): bool => $s !== '' && $s !== '.');
        $source = implode('/', $segments);
        if ($source === '') {
            return null;
        }

        if (preg_match('#(?:^|/)\.\.(?:/|$)#', $source) === 1) {
            return null;
        }

        $cut = strcspn($source, '$*?[');
        if ($cut === strlen($source)) {
            return $source;
        }

        $slash = strrpos(substr($source, 0, $cut), '/');

        return $slash === false ? null : substr($source, 0, $slash);
    }

    /** BuildKit sets these itself for this host unless `--platform` is given. */
    private static function withPlatformArgs(string $source): string
    {
        $arch = in_array(php_uname('m'), ['aarch64', 'arm64'], true) ? 'arm64' : 'amd64';
        $values = [
            'TARGETPLATFORM' => "linux/{$arch}", 'BUILDPLATFORM' => "linux/{$arch}",
            'TARGETOS' => 'linux', 'BUILDOS' => 'linux',
            'TARGETARCH' => $arch, 'BUILDARCH' => $arch,
            'TARGETVARIANT' => '', 'BUILDVARIANT' => '',
        ];

        return preg_replace_callback(
            '/\$\{(\w+)\}|\$(\w+)/',
            static function (array $m) use ($values): string {
                $name = $m[1] !== '' ? $m[1] : $m[2];

                return $values[$name] ?? $m[0];
            },
            $source
        ) ?? $source;
    }

    private function isUsable(string $relative): bool
    {
        $path = $this->projectDir.'/'.$relative;
        if (! is_file($path) || ComposeFileInspector::isHostUidMappedDockerfile($path)) {
            return false;
        }

        $contents = AccountHomeRead::contents($path);
        if (! is_string($contents)) {
            return false;
        }

        return self::missingContextSource($contents, $this->projectDir) === null
            && self::uncopiedStartFile($contents, $this->projectDir) === null;
    }
}
