<?php

namespace App\Lib\Deploy\Platform;

use App\Lib\Deploy\Platform\Probes\DjangoProbe;
use App\Lib\Deploy\Platform\Runtime\PythonRuntime;
use App\Lib\Deploy\Platform\Runtime\Ruby\RubyApp;

/**
 * A repository whose root is a library with nothing to run: a gem, a published npm package that starts no server, a
 * workspace of packages whose root runs nothing (vite), or a Python package that serves nothing. What such a repository
 * puts on the web is its documentation site.
 */
final class LibraryRepository
{
    /** Root files a Node package serves from, which a library does not ship. */
    private const NODE_SERVERS = ['server.js', 'server.mjs', 'server.ts', 'app.js'];

    /** What a published package declares it exports. */
    private const NODE_EXPORTS = ['main', 'exports', 'files', 'module'];

    /**
     * @param  bool  $rootRunsNothing  whether no recipe claimed the root, which a workspace root needs as well: its
     *                                 packages may be apps a recipe found there
     */
    public static function at(ProjectContext $context, bool $rootRunsNothing): bool
    {
        return self::isGem($context)
            || self::isNpmPackage($context)
            || ($rootRunsNothing && self::isWorkspaceRoot($context))
            || self::isPythonPackage($context);
    }

    /** `*.gemspec` and `lib/`, with no rackup file, no Rails and no Procfile web process. */
    private static function isGem(ProjectContext $context): bool
    {
        if (! self::hasGemspec($context) || ! is_dir($context->path('lib'))) {
            return false;
        }
        $app = new RubyApp($context);

        return ! $app->isRackup() && ! $app->isRails() && $app->webCommand() === null;
    }

    private static function hasGemspec(ProjectContext $context): bool
    {
        foreach (array_keys($context->files) as $name) {
            if (str_ends_with((string) $name, '.gemspec')) {
                return true;
            }
        }

        return false;
    }

    private static function isNpmPackage(ProjectContext $context): bool
    {
        $package = $context->package();
        if ($package === null || self::isPrivate($package) || $context->script('start') !== '') {
            return false;
        }

        return array_intersect(self::NODE_EXPORTS, array_keys($package)) !== [] && ! self::shipsServer($context);
    }

    private static function isWorkspaceRoot(ProjectContext $context): bool
    {
        $package = $context->package();

        return $package !== null
            && self::isPrivate($package)
            && $context->script('start') === ''
            && (isset($package['workspaces']) || $context->hasFile('pnpm-workspace.yaml'));
    }

    /** @param  array<string, mixed>  $package */
    private static function isPrivate(array $package): bool
    {
        return in_array($package['private'] ?? false, [true, 'true'], true);
    }

    private static function shipsServer(ProjectContext $context): bool
    {
        foreach (self::NODE_SERVERS as $file) {
            if ($context->isFile($file)) {
                return true;
            }
        }

        return false;
    }

    private static function isPythonPackage(ProjectContext $context): bool
    {
        $declared = PythonRuntime::declaresProject($context->contents('pyproject.toml'))
            || $context->hasFile('setup.py')
            || $context->hasFile('setup.cfg');

        return $declared
            && (new DjangoProbe)->evaluate($context) === false
            && PythonRuntime::servesNothing($context->projectDir, PythonRuntime::manifestContents($context));
    }
}
