<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Probes\BuildScriptChain;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * A package the build enters (`cd client &&`, `--cwd client`, `--prefix client`) with dependencies of its own that
 * neither a workspace nor a root install script installs: the root install never reaches it, so its build would
 * not find its tools (`tsc: command not found`).
 */
final class SubPackageInstall
{
    private const ENTERED_DIR = '/(?:\bcd\s+|--(?:cwd|prefix|dir)(?:=|\s+))[\'"]?([\w.\/-]+)[\'"]?/';

    /** $build with the install of every such package run first, each in its own directory. */
    public static function before(string $build, string $pm, ProjectContext $context): string
    {
        $installs = array_map(
            static fn (string $dir): string => '(cd '.escapeshellarg($dir).' && '
                .JsPackageManager::installCommand($pm, ProjectContext::listRootFiles($context->projectDir.'/'.$dir), [], $context->projectDir.'/'.$dir).')',
            self::uninstalledPackages($build, $context)
        );

        return $installs === [] ? $build : implode(' && ', [...$installs, $build]);
    }

    /** @return list<string> */
    private static function uninstalledPackages(string $build, ProjectContext $context): array
    {
        if (trim($build) === '' || $context->projectDir === '') {
            return [];
        }
        $root = rtrim($context->projectDir, '/');
        $members = JsWorkspaceMembers::directories($context->package() ?? [], $root);
        $lifecycle = implode("\n", array_map(
            static fn (string $name): string => $context->script($name),
            JsPackageManager::INSTALL_LIFECYCLE_SCRIPTS
        ));

        $dirs = [];
        foreach (BuildScriptChain::bodies($context->scripts(), ['' => $build]) as $body) {
            preg_match_all(self::ENTERED_DIR, $body, $m);
            foreach ($m[1] as $entered) {
                $dir = trim((string) preg_replace('#^(?:\./)+#', '', $entered), '/');
                if (self::needsInstall($root, $dir, $members, $lifecycle)) {
                    $dirs[$dir] = true;
                }
            }
        }

        return array_keys($dirs);
    }

    /** @param  list<string>  $members */
    private static function needsInstall(string $root, string $dir, array $members, string $lifecycle): bool
    {
        if ($dir === '' || $dir === '.' || str_contains($dir, '..') || in_array($dir, $members, true)
            || str_contains($lifecycle, $dir)) {
            return false;
        }
        $package = ProjectContext::readPackageJson($root.'/'.$dir);

        return $package !== null && (! empty($package['dependencies']) || ! empty($package['devDependencies']));
    }
}
