<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

use App\Lib\Deploy\Platform\Probes\MkDocsConfig;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;

/**
 * An MkDocs site built in a virtualenv of its own, with what the site needs: its docs requirements, a pyproject `docs`
 * group or extra, the project itself when the site imports it (mkdocstrings) or is themed by it, else what
 * `mkdocs get-deps` reads off the config. Zensical builds a site whose docs dependencies name it instead (Starlette).
 */
final class MkDocsBuild
{
    /** Outside the checkout, so nothing of it is served or outlives the build. */
    public const VENV = '/tmp/mkdocs';

    private const DOCS = 'docs';

    private const REQUIREMENTS = '/^requirements.*\.txt$/i';

    /** Plugins that import the package the site documents. */
    private const PROJECT_PLUGINS = ['mkdocstrings'];

    private const OWN_EXTENSION = '/^[ \t]*\[(?:project\.entry-points|tool\.poetry\.plugins)\.["\']mkdocs\.(?:plugins|themes)["\']\][ \t]*$/m';

    private const PIP = self::VENV.'/bin/pip install';

    public static function installCommand(ProjectContext $context): string
    {
        $pyproject = $context->contents('pyproject.toml');
        $files = self::requirementFiles($context);
        $steps = ['python -m venv '.self::VENV];
        if ($files !== []) {
            $steps[] = self::PIP.' '.implode(' ', array_map(static fn (string $f): string => '-r '.self::shellPath($f), $files));
        }
        $declared = self::docsDependencies($context, $pyproject);
        if ($declared !== null) {
            $steps[] = $declared;
        }
        if ($files === [] && $declared === null) {
            $steps[] = self::PIP.' mkdocs && '.self::VENV.'/bin/mkdocs get-deps | xargs -r '.self::PIP;
        }
        if (self::needsProject($context, $pyproject) && ! self::installsProject($context, $pyproject)) {
            $steps[] = self::PIP.' .';
        }

        return implode(' && ', $steps);
    }

    public static function buildCommand(ProjectContext $context): string
    {
        return self::usesZensical($context)
            ? self::VENV.'/bin/zensical build --clean'
            : self::VENV.'/bin/mkdocs build';
    }

    /**
     * The requirement files naming the docs (`docs/requirements.txt`, `requirements-docs.txt`, `requirements/docs.txt`), else
     * every root `requirements*.txt`.
     *
     * @return list<string> relative to the project
     */
    public static function requirementFiles(ProjectContext $context): array
    {
        $root = self::listed($context, '');
        $candidates = [...$root, ...self::listed($context, self::DOCS.'/'), ...self::listed($context, 'requirements/', '/\.txt$/i')];
        $docs = array_values(array_filter(
            $candidates,
            static fn (string $path): bool => str_starts_with($path, self::DOCS.'/') || stripos(basename($path), 'doc') !== false
        ));

        return $docs !== [] ? $docs : $root;
    }

    /** A `docs` dependency group, synced from uv.lock when there is one, else a `docs` extra; null when neither is declared. */
    private static function docsDependencies(ProjectContext $context, ?string $pyproject): ?string
    {
        if (PythonRuntime::declaresDependencyGroup($pyproject, self::DOCS)) {
            return $context->hasFile('uv.lock') ? self::uvSync() : self::PIP." 'pip>=25.1' && ".self::PIP.' --group '.self::DOCS;
        }

        return PythonRuntime::declaresExtra($pyproject, self::DOCS) ? self::PIP." '.[".self::DOCS."]'" : null;
    }

    private static function uvSync(): string
    {
        return self::PIP.' uv && UV_PYTHON_DOWNLOADS=never UV_PYTHON="$(command -v python)" UV_PROJECT_ENVIRONMENT='.self::VENV
            .' '.self::VENV.'/bin/uv sync --frozen --no-default-groups --group '.self::DOCS;
    }

    /** Whether the docs install already brought the project: a uv sync of a package, or the `.[docs]` extra. */
    private static function installsProject(ProjectContext $context, ?string $pyproject): bool
    {
        if (PythonRuntime::declaresDependencyGroup($pyproject, self::DOCS)) {
            return $context->hasFile('uv.lock');
        }

        return PythonRuntime::declaresExtra($pyproject, self::DOCS);
    }

    private static function needsProject(ProjectContext $context, ?string $pyproject): bool
    {
        $buildable = PythonRuntime::declaresProject($pyproject) || $context->hasFile('setup.py') || $context->hasFile('setup.cfg');
        if (! $buildable) {
            return false;
        }

        return preg_match(self::OWN_EXTENSION, (string) $pyproject) === 1 || self::loadsProjectPlugin($context->projectDir);
    }

    private static function loadsProjectPlugin(string $projectDir): bool
    {
        foreach (self::PROJECT_PLUGINS as $plugin) {
            if (MkDocsConfig::usesPlugin($projectDir, $plugin)) {
                return true;
            }
        }

        return false;
    }

    /** Whether what the site installs names Zensical and not MkDocs. */
    private static function usesZensical(ProjectContext $context): bool
    {
        $declared = implode("\n", array_map(static fn (string $f): string => (string) $context->contents($f), self::requirementFiles($context)));
        $pyproject = (string) $context->contents('pyproject.toml');
        if (PythonRuntime::declaresDependencyGroup($pyproject, self::DOCS) || PythonRuntime::declaresExtra($pyproject, self::DOCS)) {
            $declared .= "\n".$pyproject;
        }

        return self::names($declared, 'zensical') && ! self::names($declared, 'mkdocs');
    }

    private static function names(string $requirements, string $package): bool
    {
        return preg_match('/(?<![\w.-])'.preg_quote($package, '/').'(?![\w-])/i', $requirements) === 1;
    }

    /** @return list<string> */
    private static function listed(ProjectContext $context, string $folder, string $pattern = self::REQUIREMENTS): array
    {
        $dir = $folder === '' ? $context->projectDir : $context->path($folder);
        $found = [];
        foreach (ProjectContext::entries($dir) as $entry) {
            if (preg_match($pattern, $entry) === 1 && is_file($dir.'/'.$entry)) {
                $found[] = $folder.$entry;
            }
        }
        sort($found);

        return $found;
    }

    private static function shellPath(string $path): string
    {
        return preg_match('#^[A-Za-z0-9._/-]+$#', $path) === 1 ? $path : escapeshellarg($path);
    }
}
