<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Detect\PlaceholderPage;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\Python\ApplicationObject;
use App\Lib\Deploy\Platform\Runtime\Python\ChainlitScript;
use App\Lib\Deploy\Platform\Runtime\Python\StreamlitScript;
use App\Lib\Deploy\Platform\SampleDirectory;
use App\Lib\Deploy\Platform\TomlTable;

/**
 * Python, versioned by `.python-version` when it pins one, else by `requires-python` in pyproject.toml; requirements.txt pins
 * packages, not the interpreter.
 */
final class PythonRuntime implements Runtime
{
    /**
     * Bare minors, oldest first, the fallback for the catalogue's `versions`; read through {@see versions()}, which
     * answers in the `3.12` form.
     *
     * @var list<int>
     */
    public const MINORS = [10, 11, 12, 13, 14];

    public const DEFAULT_MINOR = 12;

    /**
     * slim, not alpine: a manylinux wheel does not install against musl, so alpine turns every dependency carrying a C extension
     * into a source build.
     */
    public const IMAGE_VARIANT = 'slim';

    /**
     * A const expression, so it cannot read the catalogue: for callers needing
     * a compile-time constant. {@see defaultImage()} honours a configured one.
     */
    public const IMAGE = 'python:3.'.self::DEFAULT_MINOR.'-'.self::IMAGE_VARIANT;

    /**
     * The versions a project may resolve to, oldest first, as `3.12`.
     *
     * @return list<string>
     */
    public static function versions(): array
    {
        $configured = RuntimeImageCatalog::versions('python');
        if ($configured !== []) {
            return $configured;
        }

        return array_map(static fn (int $minor): string => '3.'.$minor, self::MINORS);
    }

    /** What a project that states no version gets, as `3.12`. */
    public static function defaultVersion(): string
    {
        return RuntimeImageCatalog::defaultVersion('python') ?? '3.'.self::DEFAULT_MINOR;
    }

    public static function defaultImage(): string
    {
        return self::imageTag(self::defaultVersion());
    }

    public static function imageTag(string $version): string
    {
        $spec = RuntimeImageCatalog::spec('python', $version);

        return $spec?->from ?? 'python:'.$version.'-'.self::IMAGE_VARIANT;
    }

    /** @var list<string> */
    private const MANIFESTS = ['requirements.txt', 'pyproject.toml', 'pipfile', 'setup.py'];

    public function id(): string
    {
        return 'python';
    }

    /**
     * An exact `.python-version` pin wins over a `requires-python` range: uv and pyenv run what it names, and a venv built on
     * another minor is not the one the image runs.
     */
    public function resolve(ProjectContext $context): ?Requirement
    {
        $present = self::hasPythonManifest($context);
        if (! $present && ! $context->isFile('manage.py')) {
            return null;
        }

        $pinned = self::pinnedMinor($context->contents('.python-version'));
        if ($pinned !== null) {
            return new Requirement('python', '3.'.$pinned, '', '.python-version');
        }

        $toml = $context->contents('pyproject.toml');
        if ($toml === null
            || preg_match('/requires-python\s*=\s*[\'"]([^\'"]+)[\'"]/', self::withoutComments($toml), $matches) !== 1
        ) {
            return new Requirement('python', self::defaultVersion(), '', 'engine default');
        }

        return self::requiredByPyproject($matches[1]);
    }

    /**
     * Whether a Python manifest is present; a pyproject.toml only when it declares a project, as the name is TOML's generic
     * config file and tools such as ruff or codespell borrow it.
     *
     * @see declaresProject()
     */
    public static function hasPythonManifest(ProjectContext $context): bool
    {
        $present = false;
        foreach (self::MANIFESTS as $manifest) {
            if (! $context->hasFile($manifest)) {
                continue;
            }
            if ($manifest === 'pyproject.toml' && ! self::declaresProject($context->contents($manifest))) {
                continue;
            }
            $present = true;
            break;
        }

        return $present;
    }

    /**
     * The default when the whole `requires-python` range allows it, else the allowed known version nearest the default: pip installs
     * the newest releases, which often need a newer Python than the project's floor. A range no known version satisfies, or one
     * not read, gets the oldest known version at its floor, or the floor itself when it is newer than all of them.
     */
    private static function requiredByPyproject(string $constraint): Requirement
    {
        $minor = self::parseMinor($constraint);
        if ($minor === null) {
            return new Requirement('python', self::defaultVersion(), $constraint, 'engine default');
        }

        $nearest = self::nearestToDefault(self::allowedVersions($constraint));
        if ($nearest !== null) {
            return new Requirement('python', $nearest, $constraint, 'pyproject.toml requires-python');
        }

        $wanted = '3.'.$minor;
        foreach (self::versions() as $known) {
            if (version_compare($known, $wanted, '>=')) {
                return new Requirement('python', $known, $constraint, 'pyproject.toml requires-python');
            }
        }

        return new Requirement('python', $wanted, $constraint, 'pyproject.toml requires-python');
    }

    /**
     * The known versions every clause of a PEP 440 specifier set allows (and Poetry's `^3.11`, which some copy here), judged per minor since an image carries that minor's
     * newest patch; null when a clause is not read, so a garbage `requires-python` keeps the floor reading.
     *
     * @return list<string>|null
     */
    private static function allowedVersions(string $constraint): ?array
    {
        $clauses = [];
        foreach (explode(',', $constraint) as $clause) {
            if (preg_match(
                '/^\s*(~=|===|==|!=|<=|>=|<|>|\^)\s*v?(\d+)(?:\.(\d+|\*))?(?:\.(\d+|\*))?(?:[.\-_]?[a-z]+\d*)*\s*$/i',
                $clause,
                $m
            ) !== 1) {
                return null;
            }
            $clauses[] = [$m[1], (int) $m[2], $m[3] ?? '', $m[4] ?? ''];
        }

        $allowed = [];
        foreach (self::versions() as $known) {
            if (preg_match('/^3\.(\d+)$/', $known, $k) !== 1) {
                continue;
            }
            foreach ($clauses as [$operator, $major, $minor, $patch]) {
                if (! self::clauseAllowsMinor($operator, $major, $minor, $patch, (int) $k[1])) {
                    continue 2;
                }
            }
            $allowed[] = $known;
        }

        return $allowed;
    }

    /**
     * Whether some patch of 3.$candidate satisfies one clause. `>3.11` and `!=3.11` still allow a later 3.11 patch, so only
     * `!=3.11.*` rules the minor out, and `<3.12.5` keeps 3.12 while `<3.12` does not.
     */
    private static function clauseAllowsMinor(string $operator, int $major, string $minor, string $patch, int $candidate): bool
    {
        if ($minor === '*') {
            return in_array($operator, ['==', '==='], true) ? $major === 3 : ($operator === '!=' ? $major !== 3 : false);
        }

        $order = (3 <=> $major) ?: ($candidate <=> (int) $minor);
        $patchWildcard = $patch === '*';

        return match ($operator) {
            '>=', '>' => $order >= 0,
            '<=' => $order <= 0,
            '<' => ($patch !== '' && ! $patchWildcard && (int) $patch > 0) ? $order <= 0 : $order < 0,
            '==', '===' => $minor === '' ? $major === 3 : $order === 0,
            '!=' => ! $patchWildcard || $order !== 0,
            '~=' => $patch === '' ? ($major === 3 && $order >= 0) : $order === 0,
            '^' => $major === 3 && $order >= 0,
            default => false,
        };
    }

    /**
     * The default when allowed, else the allowed version with the nearest minor, the newer on a tie.
     *
     * @param  list<string>|null  $allowed
     */
    private static function nearestToDefault(?array $allowed): ?string
    {
        if ($allowed === null || $allowed === []) {
            return null;
        }

        $default = self::defaultVersion();
        if (in_array($default, $allowed, true)) {
            return $default;
        }

        $defaultMinor = self::parseMinor($default) ?? self::DEFAULT_MINOR;
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($allowed as $version) {
            $distance = abs((int) self::parseMinor($version) - $defaultMinor);
            if ($distance <= $bestDistance) {
                $best = $version;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    public function image(Requirement $requirement): string
    {
        return self::imageTag($requirement->version);
    }

    /**
     * The 3.x minor on the first version line of a .python-version
     * (`3.11.13`, `3.11`, `cpython@3.11`, `cpython-3.11.13-linux-x86_64-gnu`).
     */
    private static function pinnedMinor(?string $file): ?int
    {
        foreach (preg_split('/\R/', (string) $file) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            return preg_match('/(?:^|[^0-9.])3\.(\d+)(?:\.\d+)?(?:[^0-9.]|$)/', $line, $m) === 1 ? (int) $m[1] : null;
        }

        return null;
    }

    /** Lowest 3.x minor a `>=3.11`-shaped constraint allows. */
    private static function parseMinor(string $constraint): ?int
    {
        if (preg_match('/3\s*\.\s*(\d+)/', $constraint, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * The project's virtualenv, so the app runs from the stock image with nothing baked or exported, as PHP's `vendor/` does: a
     * redeploy replaces files, not layers, and host build and container both see it at /app.
     */
    public const VENV = '.venv';

    /**
     * Re-running `venv` keeps a rebuild's packages (no --upgrade-deps: it reinstalls pip every deploy), and pip keeps the cache the
     * host build mounts. Tool config still gets the venv every start runs through; a lockless package needs `pip install .`.
     *
     * @param  array<string, true>  $files
     */
    public static function installCommand(array $files, ?string $pyproject = null): string
    {
        $venv = 'python -m venv '.self::VENV.' && ';
        $pip = self::VENV.'/bin/pip install ';

        if (isset($files['requirements.txt'])) {
            return $venv.$pip.'-r requirements.txt';
        }
        if (isset($files['pipfile'])) {
            return self::pipenvInstall($files, $venv, $pip);
        }
        if (self::isNonPackagePoetry($pyproject)) {
            return self::poetryInstall($venv, $pip);
        }

        if (isset($files['uv.lock'])) {
            return self::uvInstall($pyproject, $venv, $pip);
        }

        if (self::declaresNothingToInstall($files, $pyproject)) {
            return 'python -m venv '.self::VENV;
        }

        return $venv.$pip.'.';
    }

    /**
     * A committed Pipfile.lock is installed as-is, like `uv sync --frozen`: `install --deploy` aborts when the lock's hash lags
     * the Pipfile, though the project's own image installs it with `pipenv sync`.
     *
     * @param  array<string, true>  $files
     */
    private static function pipenvInstall(array $files, string $venv, string $pip): string
    {
        $pipenv = isset($files['pipfile.lock']) ? 'sync' : 'install --deploy';

        return $venv.$pip.'pipenv && '.self::VENV.'/bin/pipenv '.$pipenv;
    }

    /**
     * `package-mode = false` is a program, whose root `pip install .` cannot build, so `poetry install --no-root` installs only
     * the dependencies, into the same .venv through VIRTUAL_ENV rather than one under a cache the runtime never reads.
     */
    private static function poetryInstall(string $venv, string $pip): string
    {
        return $venv.$pip.'poetry'
            .' && VIRTUAL_ENV="$PWD/'.self::VENV.'" '.self::VENV
            .'/bin/poetry install --no-root --no-interaction';
    }

    /**
     * `sync --frozen` installs the committed lock with every group (`--no-dev` drops runtime sets kept under `dev`), the project
     * only with a [build-system] (pip cannot skip the root); UV_PYTHON keeps the venv off a CPython uv would download outside /app.
     */
    private static function uvInstall(?string $pyproject, string $venv, string $pip): string
    {
        return $venv.$pip.'uv'
            .' && UV_PYTHON_DOWNLOADS=never UV_PYTHON="$(command -v python)"'
            .' VIRTUAL_ENV="$PWD/'.self::VENV.'" '.self::VENV
            .'/bin/uv sync --frozen'.self::uvGroupOption($pyproject).(self::isUvPackage($pyproject) ? '' : ' --no-install-project');
    }

    /** Dependency groups that name what a server runs, in the order one is picked. */
    private const UV_SERVER_GROUPS = ['server', 'web', 'app', 'api', 'backend', 'prod', 'production', 'runtime'];

    /**
     * A project depending on nothing but keeping its runtime set in a named group gets only `dev` from a plain sync, so
     * that group is added, or every group when none names the server. A project choosing its own `default-groups` is left alone.
     */
    private static function uvGroupOption(?string $pyproject): string
    {
        if ($pyproject === null || ! self::declaresNoDependencies($pyproject)
            || preg_match('/^[ \t]*default-groups[ \t]*=/m', (string) TomlTable::body($pyproject, 'tool.uv')) === 1) {
            return '';
        }
        $groups = array_values(array_diff(self::dependencyGroups($pyproject), ['dev']));
        if ($groups === []) {
            return '';
        }
        foreach (self::UV_SERVER_GROUPS as $server) {
            if (in_array($server, $groups, true)) {
                return ' --group '.$server;
            }
        }

        return ' --all-groups';
    }

    private static function declaresNoDependencies(string $pyproject): bool
    {
        $project = (string) TomlTable::body($pyproject, 'project');

        return preg_match('/^[ \t]*dependencies[ \t]*=/m', $project) !== 1
            || preg_match('/^[ \t]*dependencies[ \t]*=[ \t]*\[\s*\]/m', $project) === 1;
    }

    /** @return list<string> the group names `[dependency-groups]` declares */
    private static function dependencyGroups(string $pyproject): array
    {
        return self::listNames((string) TomlTable::body($pyproject, 'dependency-groups'));
    }

    /** @return list<string> the names a table assigns a list to, as `docs = [` */
    private static function listNames(string $table): array
    {
        preg_match_all('/^[ \t]*"?([A-Za-z0-9][A-Za-z0-9._-]*)"?[ \t]*=[ \t]*\[/m', $table, $m);

        return $m[1];
    }

    /** Whether `[dependency-groups]` declares $group (PEP 735), installed with `pip install --group`. */
    public static function declaresDependencyGroup(?string $pyproject, string $group): bool
    {
        return $pyproject !== null && in_array($group, self::dependencyGroups($pyproject), true);
    }

    /** Whether `[project.optional-dependencies]` declares the extra $extra, installed with `pip install '.[extra]'`. */
    public static function declaresExtra(?string $pyproject, string $extra): bool
    {
        return $pyproject !== null
            && in_array($extra, self::listNames((string) TomlTable::body($pyproject, 'project.optional-dependencies')), true);
    }

    /** uv builds and installs a project only when it names a build backend. */
    private static function isUvPackage(?string $pyproject): bool
    {
        return $pyproject !== null
            && TomlTable::has($pyproject, 'project')
            && TomlTable::has($pyproject, 'build-system');
    }

    /**
     * Whether {@see installCommand()} installs the project itself, which provides its console scripts.
     *
     * @param  array<string, true>  $files
     */
    private static function installsProject(array $files, ?string $pyproject): bool
    {
        if (isset($files['requirements.txt']) || isset($files['pipfile'])
            || self::isNonPackagePoetry($pyproject)) {
            return false;
        }
        if (isset($files['uv.lock'])) {
            return self::isUvPackage($pyproject);
        }

        return ! self::declaresNothingToInstall($files, $pyproject);
    }

    /**
     * Whether the only manifest is a pyproject declaring no project, which {@see declaresProject()} answers: nothing to build or
     * install. A `setup.py` or `setup.cfg` beside it is metadata this reader cannot see, so it is never judged alone.
     *
     * @param  array<string, true>  $files
     */
    public static function declaresNothingToInstall(array $files, ?string $pyproject): bool
    {
        if ($pyproject === null
            || isset($files['setup.py'])
            || isset($files['setup.cfg'])
        ) {
            return false;
        }

        return ! self::declaresProject($pyproject);
    }

    /**
     * Whether a pyproject.toml is a Python project manifest (`[project]` or `[tool.poetry]`), not a tool's settings. Not
     * `[build-system]`: non-Python applications carry one too.
     */
    public static function declaresProject(?string $pyproject): bool
    {
        return $pyproject !== null
            && (TomlTable::has($pyproject, 'project') || TomlTable::has($pyproject, 'tool.poetry'));
    }

    /**
     * Whether this pyproject is a Poetry application, `package-mode = false` in any of Poetry's boolean spellings, inside
     * `[tool.poetry]` only: there is no importable package to build, so pip cannot install the project.
     */
    public static function isNonPackagePoetry(?string $pyproject): bool
    {
        if ($pyproject === null) {
            return false;
        }
        $section = TomlTable::body($pyproject, 'tool.poetry');

        return $section !== null && preg_match('/^\s*package-mode\s*=\s*false\s*(?:#.*)?$/mi', $section) === 1;
    }

    /** The venv's interpreter, which is what every Python command must run under. */
    public static function python(): string
    {
        return self::VENV.'/bin/python';
    }

    /** The port the recipe publishes and a server has to bind; python.yaml declares the same. */
    public const PORT = 8000;

    /**
     * Where the last-resort server serves from: a directory of our own, so it cannot publish the project.
     */
    public const PLACEHOLDER_DIR = '.panelalpha-not-started';

    /** Modules that conventionally hold the application object, in order. */
    private const ENTRYPOINTS = ['app.py', 'main.py', 'wsgi.py', 'asgi.py', 'server.py'];

    /**
     * Modules a declared server imports in the nested search; the root search takes every entry point, but below it `app.py`
     * beside a manage.py is a Django application module, not a server target.
     *
     * @var list<string>
     */
    private const WSGI_MODULES = ['wsgi.py', 'asgi.py'];

    /**
     * A declared WSGI or ASGI server wins over running the module (a Flask `app.run()` binds 127.0.0.1:5000, answering nothing on
     * the published port), and with neither a root Flask app runs under Flask's own CLI; the root, where a project states itself,
     * before a nested Django project, then the project's scripts.
     *
     * @param  list<string>  $manifests  contents of requirements.txt and friends
     */
    public static function startCommand(string $projectDir, array $manifests = []): string
    {
        $projectDir = rtrim($projectDir, '/');

        return self::entryPointCommand($projectDir, $manifests)
            ?? self::declaredScriptCommand($projectDir)
            ?? self::applicationObjectCommand($projectDir, $manifests)
            ?? self::lastResortServer();
    }

    /**
     * The manifests {@see startCommand()} reads for a declared server, as their contents.
     *
     * @return list<string>
     */
    public static function manifestContents(ProjectContext $context): array
    {
        $contents = [];
        foreach (['requirements.txt', 'pyproject.toml', 'Pipfile'] as $name) {
            $body = $context->contents($name);
            if (is_string($body) && $body !== '') {
                $contents[] = $body;
            }
        }

        return $contents;
    }

    /**
     * Whether nothing in the project serves: no entry point, root program or application object, only the placeholder or
     * a `[project.scripts]` entry, which is a package's command line (mkdocs, flask) rather than a server.
     *
     * @param  list<string>  $manifests  contents of requirements.txt and friends
     */
    public static function servesNothing(string $projectDir, array $manifests = []): bool
    {
        $projectDir = rtrim($projectDir, '/');

        return self::entryPointCommand($projectDir, $manifests) === null
            && self::soleMainScript($projectDir) === null
            && self::applicationObjectCommand($projectDir, $manifests) === null;
    }

    /**
     * A declared server over a root application module, a Streamlit or Chainlit app, a root entry script, then a declared server over
     * a nested module: what the project states it runs, before its scripts.
     *
     * @param  list<string>  $manifests
     */
    private static function entryPointCommand(string $projectDir, array $manifests): ?string
    {
        $server = self::declaredServer($manifests);

        $root = self::applicationModule($projectDir, self::ENTRYPOINTS);
        if ($root !== null && $server !== null) {
            return self::serverCommand($server, $root[0], $root[1], '');
        }

        $script = self::streamlitCommand($projectDir, $manifests)
            ?? self::chainlitCommand($projectDir, $manifests)
            ?? ($server === null ? self::flaskCommand($projectDir, $manifests) : null)
            ?? self::rootScriptCommand($projectDir);
        if ($script !== null || $server === null) {
            return $script;
        }

        $nested = self::nestedServableModule($projectDir);

        return $nested === null ? null : self::serverCommand($server, $nested[0], $nested[1], $nested[2]);
    }

    /**
     * A declared server pointed at the one application object found below the root, before giving up: an ASGI app
     * only under uvicorn and a WSGI app only under gunicorn, as the other server cannot serve it.
     *
     * @param  list<string>  $manifests
     */
    private static function applicationObjectCommand(string $projectDir, array $manifests): ?string
    {
        $found = ApplicationObject::find($projectDir);
        if ($found === null) {
            return null;
        }
        $server = self::serverFor($found->interface, $manifests);

        return $server === null
            ? null
            : self::serverCommand($server, $found->module, $found->callable, $found->searchPath);
    }

    /** @param  list<string>  $manifests */
    private static function serverFor(?string $interface, array $manifests): ?string
    {
        $wanted = match ($interface) {
            ApplicationObject::ASGI => 'uvicorn',
            ApplicationObject::WSGI => 'gunicorn',
            default => null,
        };
        if ($wanted === null) {
            return self::declaredServer($manifests);
        }

        return self::declares($manifests, $wanted) ? $wanted : null;
    }

    /**
     * A declared Streamlit app under its own server, on the published port and address, headless so it does not wait to
     * open a browser.
     *
     * @param  list<string>  $manifests
     */
    private static function streamlitCommand(string $projectDir, array $manifests): ?string
    {
        if (! self::declares($manifests, 'streamlit')) {
            return null;
        }
        $script = StreamlitScript::find($projectDir);

        return $script === null ? null : self::VENV.'/bin/streamlit run '.self::shellPath(self::notAnOption($script))
            .' --server.address 0.0.0.0 --server.port '.self::PORT.' --server.headless true';
    }

    /**
     * A declared Chainlit app under its own server, on the published port and address, headless so it does not try to open a
     * browser. `python app.py` serves on 127.0.0.1 only, or imports the handlers and exits.
     *
     * @param  list<string>  $manifests
     */
    private static function chainlitCommand(string $projectDir, array $manifests): ?string
    {
        if (! self::declares($manifests, 'chainlit')) {
            return null;
        }
        $script = ChainlitScript::find($projectDir);

        return $script === null ? null : self::VENV.'/bin/chainlit run '.self::shellPath(self::notAnOption($script))
            .' --host 0.0.0.0 --port '.self::PORT.' --headless';
    }

    /**
     * A root entry point run as a script. A wsgi.py or asgi.py only with a `__main__` guard: it is a hand-off to a server, and
     * running it imports the module and exits, so the account crash-loops with nothing bound.
     */
    private static function rootScriptCommand(string $projectDir): ?string
    {
        $file = self::rootScript($projectDir);

        return $file === null ? null : self::python().' '.$file;
    }

    /** The root entry point {@see rootScriptCommand()} runs, or null when there is none. */
    private static function rootScript(string $projectDir): ?string
    {
        foreach (self::ENTRYPOINTS as $file) {
            if (! is_file($projectDir.'/'.$file)) {
                continue;
            }
            if (self::isServerHandoff($file) && ! self::hasMainGuard($projectDir.'/'.$file)) {
                continue;
            }

            return $file;
        }

        return null;
    }

    /**
     * A root Flask application under Flask's own CLI, on the published address and port. Run as a script, `app.run()` binds
     * the development default, 127.0.0.1 (on 5000 or the port it names), which nothing outside the container reaches; with
     * no `__main__` block the script imports and exits. Only when Flask is declared and the module's `__main__` block does
     * nothing but `<app>.run(...)`, so nothing the script would run first is skipped. `env` because the serve line is exec'd,
     * and FLASK_APP rather than `--app`, which Flask before 2.2 does not know.
     *
     * @param  list<string>  $manifests
     */
    private static function flaskCommand(string $projectDir, array $manifests): ?string
    {
        if (! self::declares($manifests, 'flask')) {
            return null;
        }
        $file = self::rootScript($projectDir);
        $contents = $file === null ? null : AccountHomeRead::contents($projectDir.'/'.$file);
        if ($file === null || ! is_string($contents)) {
            return null;
        }
        $callable = null;
        foreach (['app', 'application'] as $name) {
            if (preg_match('/^'.$name.'\s*=\s*(?:flask\.)?Flask\s*\(/m', $contents) === 1) {
                $callable = $name;
                break;
            }
        }
        if ($callable === null || ! self::mainOnlyRuns($contents, $callable)) {
            return null;
        }

        return 'env FLASK_APP='.substr($file, 0, -3).':'.$callable
            .' '.self::python().' -m flask run --host 0.0.0.0 --port '.self::PORT;
    }

    /**
     * Whether the module's top-level `__main__` block, if it has one, is a single `<callable>.run(...)` call and nothing else.
     */
    private static function mainOnlyRuns(string $contents, string $callable): bool
    {
        $lines = preg_split('/\R/', $contents) ?: [];
        $body = null;
        foreach ($lines as $line) {
            if ($body === null) {
                if (preg_match('/^if\s+__name__\s*==\s*[\'"]__main__[\'"]\s*:(.*)$/', $line, $m) === 1) {
                    $body = [$m[1]];
                } elseif (preg_match('/^if\s+__name__\s*==/', $line) === 1) {
                    return false;
                }

                continue;
            }
            if (trim($line) !== '' && preg_match('/^[ \t]/', $line) !== 1 && ! str_starts_with($line, '#')) {
                break;
            }
            $body[] = $line;
        }
        if ($body === null) {
            return true;
        }

        $statement = trim(self::withoutComments(implode("\n", $body)));
        $prefix = $callable.'.run(';
        if (! str_starts_with($statement, $prefix)) {
            return false;
        }
        $depth = 0;
        $length = strlen($statement);
        for ($i = strlen($prefix) - 1; $i < $length; $i++) {
            $depth += match ($statement[$i]) {
                '(' => 1,
                ')' => -1,
                default => 0,
            };
            if ($depth === 0) {
                return trim(substr($statement, $i + 1), " \t\n;") === '';
            }
        }

        return false;
    }

    /** The console script the project declares, else its one root script with a `__main__` guard. */
    private static function declaredScriptCommand(string $projectDir): ?string
    {
        $script = self::consoleScript($projectDir);
        if ($script !== null) {
            return self::VENV.'/bin/'.$script;
        }

        $main = self::soleMainScript($projectDir);
        if ($main !== null) {
            return self::python().' '
                .(preg_match('#^[A-Za-z0-9._-]+$#', $main) === 1 ? $main : escapeshellarg($main));
        }

        return null;
    }

    /**
     * The `[project.scripts]` entry to start, when the install puts it in the venv: the only one, or the one named after the
     * project (PEP 503 normalised); several with none of them the project's own is a guess, and null.
     */
    private static function consoleScript(string $projectDir): ?string
    {
        $pyproject = AccountHomeRead::contents($projectDir.'/pyproject.toml');
        if (! is_string($pyproject)
            || ! self::installsProject(ProjectContext::listRootFiles($projectDir), $pyproject)
        ) {
            return null;
        }
        $table = TomlTable::body($pyproject, 'project.scripts') ?? '';
        preg_match_all('/^[ \t]*["\']?([A-Za-z0-9._-]+)["\']?[ \t]*=/m', $table, $matches);
        $scripts = array_values(array_unique($matches[1]));
        if (count($scripts) <= 1) {
            return $scripts[0] ?? null;
        }

        $normalise = static fn (string $name): string => strtolower((string) preg_replace('/[-_.]+/', '-', $name));
        $project = TomlTable::body($pyproject, 'project') ?? '';
        if (preg_match('/^[ \t]*name[ \t]*=[ \t]*["\']([^"\']+)["\']/m', $project, $name) !== 1) {
            return null;
        }
        $own = array_filter(
            $scripts,
            static fn (string $script): bool => $normalise($script) === $normalise($name[1])
        );

        return count($own) === 1 ? reset($own) : null;
    }

    /**
     * The single root-level `*.py` that runs as a program. Tooling and tests
     * are not candidates, and two programs are a guess, so null.
     */
    private static function soleMainScript(string $projectDir): ?string
    {
        $found = null;
        foreach (ProjectContext::entries($projectDir) as $entry) {
            if (! str_ends_with($entry, '.py') || ! is_file($projectDir.'/'.$entry)
                || in_array(strtolower($entry), ['setup.py', 'conftest.py', 'manage.py', 'noxfile.py'], true)
                || preg_match('/^test_|_test\.py$/i', $entry) === 1
                || ! self::hasMainGuard($projectDir.'/'.$entry)
            ) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = $entry;
        }

        return $found;
    }

    /**
     * A declared server importing `module:callable`, gunicorn on 0.0.0.0, not its 127.0.0.1 default, to be reachable from outside
     * the container. The search-path flag appears only for a module below the working directory, a nested Django package.
     */
    private static function serverCommand(string $server, string $module, string $callable, string $searchPath): string
    {
        if ($server === 'uvicorn') {
            return self::VENV.'/bin/uvicorn'
                .self::searchPathOption('uvicorn', $searchPath)
                .' '.$module.':'.$callable
                .' --host 0.0.0.0 --port '.self::PORT;
        }

        return self::VENV.'/bin/gunicorn --bind 0.0.0.0:'.self::PORT
            .' --timeout 120'.self::searchPathOption('gunicorn', $searchPath)
            .' '.$module.':'.$callable;
    }

    /** `wsgi.py` and `asgi.py` name a callable for a server to import. */
    private static function isServerHandoff(string $file): bool
    {
        return $file === 'wsgi.py' || $file === 'asgi.py';
    }

    private static function hasMainGuard(string $path): bool
    {
        $contents = AccountHomeRead::contents($path);

        return is_string($contents)
            && preg_match('/^if\s+__name__\s*==/m', $contents) === 1;
    }

    /**
     * Nothing is runnable, yet an account that answers is easier to diagnose than one crash-looping: one generated page from an
     * empty directory, never the checkout (it would publish `/.git/config`), titled so `not-placeholder` does not report it healthy.
     */
    private static function lastResortServer(): string
    {
        $dir = self::PLACEHOLDER_DIR;
        $page = '<!doctype html><title>'.PlaceholderPage::NOT_CONFIGURED_TITLE.'</title>'
            .'<h1>This application did not start</h1>'
            .'<p>PanelAlpha found no Python entry point in this repository, so nothing is running. '
            .'Name the entry point in a panelalpha.yaml, declare one [project.scripts] entry, or add one of: '
            .implode(', ', self::ENTRYPOINTS).'.</p>';

        return 'mkdir -p '.$dir
            ." && printf '%s' ".escapeshellarg($page).' > '.$dir.'/index.html'
            .' && '.self::python().' -m http.server '.self::PORT.' --directory '.$dir;
    }

    /**
     * gunicorn first: a project listing both normally serves a WSGI app through gunicorn with a uvicorn worker class, and gunicorn
     * takes the bind address.
     *
     * @param  list<string>  $manifests
     */
    private static function declaredServer(array $manifests): ?string
    {
        foreach (['gunicorn', 'uvicorn'] as $server) {
            if (self::declares($manifests, $server)) {
                return $server;
            }
        }

        return null;
    }

    /** @param  list<string>  $manifests */
    private static function declares(array $manifests, string $server): bool
    {
        $text = strtolower(self::withoutComments(implode("\n", array_filter($manifests, 'is_string'))));

        return preg_match('/(?<![a-z0-9_.-])'.$server.'(?![a-z0-9_.-])/', $text) === 1;
    }

    /** A requirements.txt or TOML text without its `#` comments, which start a line or follow whitespace. */
    private static function withoutComments(string $text): string
    {
        return (string) preg_replace('/(?:^|[ \t])#[^\n]*/m', '', $text);
    }

    /**
     * A Django project below the root as [module, callable, search path], such as `netbox.wsgi` with `netbox/` on the path.
     * Only with a declared server: a WSGI module run as a script would crash-loop the account.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private static function nestedServableModule(string $projectDir): ?array
    {
        foreach (self::djangoProjectLayout($projectDir) as $module) {
            $contents = AccountHomeRead::contents($projectDir.'/'.$module[2]);
            if (! is_string($contents)) {
                continue;
            }
            foreach (['application', 'app'] as $callable) {
                if (preg_match('/^'.$callable.'\s*=/m', $contents) === 1) {
                    return [$module[0], $callable, $module[1]];
                }
            }
        }

        return null;
    }

    /**
     * The WSGI/ASGI modules of every Django project, as [module, search path, file], outermost first: a package holding `wsgi.py`
     * beside a `manage.py`, which keeps out one vendored in a library, as Django never writes one without its manage.py.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    private static function djangoProjectLayout(string $projectDir): array
    {
        $candidates = [];
        foreach (self::managePyDirs($projectDir) as $relative) {
            $projectDirOf = $relative === '' ? $projectDir : $projectDir.'/'.$relative;
            foreach (self::WSGI_MODULES as $module) {
                foreach (ProjectContext::entries($projectDirOf) as $entry) {
                    if ($entry === '.' || $entry === '..' || $entry[0] === '.' || self::isNoiseDir($entry)) {
                        continue;
                    }
                    if (! is_file($projectDirOf.'/'.$entry.'/'.$module)
                        || ! is_file($projectDirOf.'/'.$entry.'/__init__.py')) {
                        continue;
                    }
                    $package = $relative === '' ? $entry : $relative.'/'.$entry;
                    $candidates[] = [
                        basename($entry).'.'.basename($module, '.py'),
                        $relative,
                        $package.'/'.$module,
                    ];
                }
            }
        }

        return $candidates;
    }

    /**
     * The directory holding the project's `manage.py`, relative to the root (`''` for the root), or null; one in a test or example
     * directory is never it. Asked by the `django` probe and the Django recipe's commands, so they cannot disagree about a layout.
     */
    public static function djangoManageDir(string $projectDir): ?string
    {
        foreach (self::managePyDirs(rtrim($projectDir, '/')) as $dir) {
            if (! SampleDirectory::contains($dir)) {
                return $dir;
            }
        }

        return null;
    }

    /**
     * `manage.py` by its path from the root, not after a `cd`, which would lose the root's venv; Python puts the script's directory
     * on `sys.path`. Quoted only when needed: a directory name may hold a metacharacter, but `'manage.py'` would fill every log.
     *
     * @see nestedServableModule() for the same reasoning behind a declared server's `--pythonpath`
     */
    public static function manageCommand(string $projectDir, string $arguments): string
    {
        $dir = self::djangoManageDir($projectDir);
        $script = $dir === null || $dir === '' ? 'manage.py' : $dir.'/manage.py';

        return self::python().' '.self::shellPath(self::notAnOption($script)).' '.$arguments;
    }

    /** A path as one shell word: bare when it holds only `[A-Za-z0-9._/-]`, escaped otherwise. */
    private static function shellPath(string $path): string
    {
        return preg_match('#^[A-Za-z0-9._/-]+\z#', $path) === 1 ? $path : escapeshellarg($path);
    }

    /** A relative path led by `./` when it starts with `-`, so the program it is handed to does not read an option. */
    private static function notAnOption(string $path): string
    {
        return str_starts_with($path, '-') ? './'.$path : $path;
    }

    /**
     * How a Django project is served: a WSGI/ASGI server it declared, against its own module, and `manage.py runserver`, the
     * development server that says so on every boot, only when it declared none.
     *
     * @param  list<string>  $manifests  contents of requirements.txt and friends
     */
    public static function djangoStartCommand(string $projectDir, array $manifests = []): string
    {
        $projectDir = rtrim($projectDir, '/');
        $server = self::declaredServer($manifests);
        if ($server !== null) {
            $nested = self::nestedServableModule($projectDir);
            if ($nested !== null) {
                return self::serverCommand($server, $nested[0], $nested[1], $nested[2]);
            }
        }

        return self::manageCommand($projectDir, 'runserver 0.0.0.0:'.self::PORT);
    }

    /**
     * Whether a `manage.py` is Django's, as the name alone is not: it says so itself, or, trimmed
     * to a shebang, sits beside a package holding `wsgi.py`/`asgi.py`, the shape `django-admin startproject` writes.
     */
    private static function isDjangoManagePy(string $dir): bool
    {
        $contents = AccountHomeRead::contents($dir.'/manage.py');
        if (is_string($contents) && $contents !== ''
            && preg_match(
                '/DJANGO_SETTINGS_MODULE|execute_from_command_line|from\s+django\b|import\s+django\b/',
                $contents
            ) === 1
        ) {
            return true;
        }

        foreach (ProjectContext::entries($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.' || self::isNoiseDir($entry)) {
                continue;
            }
            $package = $dir.'/'.$entry;
            if (! is_file($package.'/__init__.py')) {
                continue;
            }
            foreach (self::WSGI_MODULES as $module) {
                if (is_file($package.'/'.$module)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Directories holding a *Django* `manage.py`, relative to the root, the root first; three levels at most, as a Django project
     * does not keep its manage.py four levels down.
     *
     * @return list<string>
     */
    private static function managePyDirs(string $projectDir, string $relative = '', int $depth = 0): array
    {
        $dirs = [];
        $dir = $relative === '' ? $projectDir : $projectDir.'/'.$relative;
        if (is_file($dir.'/manage.py') && self::isDjangoManagePy($dir)) {
            $dirs[] = $relative;
        }
        if ($depth >= 3) {
            return $dirs;
        }
        foreach (ProjectContext::entries($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.' || self::isNoiseDir($entry)) {
                continue;
            }
            if (! is_dir($dir.'/'.$entry)) {
                continue;
            }
            $child = $relative === '' ? $entry : $relative.'/'.$entry;
            $dirs = array_merge($dirs, self::managePyDirs($projectDir, $child, $depth + 1));
        }

        return $dirs;
    }

    /** Directories never worth descending into for a project entry point. */
    private static function isNoiseDir(string $name): bool
    {
        return in_array($name, [
            '__pycache__', 'node_modules', 'site-packages', 'dist-packages',
            'venv', '.venv', '.tox', '.nox', '.eggs', 'build', 'dist',
        ], true);
    }

    /**
     * The module holding the application object, and the name it is bound to.
     *
     * @param  list<string>  $files  basenames to look for, in order
     * @return array{0: string, 1: string}|null module and callable name
     */
    private static function applicationModule(string $dir, array $files): ?array
    {
        foreach ($files as $file) {
            $path = $dir.'/'.$file;
            if (! is_file($path)) {
                continue;
            }
            $contents = AccountHomeRead::contents($path);
            if (! is_string($contents)) {
                continue;
            }
            foreach (['app', 'application'] as $name) {
                if (preg_match('/^'.$name.'\s*=/m', $contents) === 1) {
                    return [substr($file, 0, -3), $name];
                }
            }
        }

        return null;
    }

    /**
     * The flag putting the package directory on the import path (gunicorn `--pythonpath`, uvicorn `--app-dir`), or '' when the
     * module imports as it is; without it the nested module cannot be imported and gunicorn exits.
     */
    private static function searchPathOption(string $server, string $searchPath): string
    {
        if ($searchPath === '') {
            return '';
        }

        $flag = $server === 'uvicorn' ? '--app-dir' : '--pythonpath';

        return " {$flag}=".self::shellPath($searchPath);
    }

    public function defaultRequirement(): Requirement
    {
        return new Requirement('python', self::defaultVersion(), '', 'engine default');
    }

    /**
     * @return list<string>
     */
    public function supportedVersions(): array
    {
        return self::versions();
    }
}
