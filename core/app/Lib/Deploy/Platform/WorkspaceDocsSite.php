<?php

namespace App\Lib\Deploy\Platform;

use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\JsWorkspaceMembers;

/**
 * A library's documentation site that is a member of the repository's JS workspace and has no lockfile of its own
 * (vite's docs/, jest's website/): its dependencies are the workspace's, so the whole workspace is installed at the
 * checkout root with the root's lockfile and manager, and only the site is built, in its folder. A site running one
 * of the workspace's own packages (vite's docs run vite itself) has the root's `build` run before it.
 */
final class WorkspaceDocsSite
{
    /** The decision's install runs at the checkout root and its build from there. */
    public const INSTALLS_WORKSPACE = 'installs_workspace';

    /** What a workspace's test tooling would download into a build that only writes pages. */
    public const NO_BROWSER_DOWNLOADS = [
        'PLAYWRIGHT_SKIP_BROWSER_DOWNLOAD' => '1',
        'PUPPETEER_SKIP_DOWNLOAD' => '1',
        'PUPPETEER_SKIP_CHROMIUM_DOWNLOAD' => '1',
        'CYPRESS_INSTALL_BINARY' => '0',
    ];

    private const WORKSPACE_PROTOCOL = 'workspace:';

    /**
     * $decision, built as the workspace's member when $folder is one.
     *
     * @param  array<string, mixed>  $decision  the site's, detected in $folder
     * @return array<string, mixed>
     */
    public static function adapt(ProjectContext $root, string $folder, array $decision): array
    {
        if (! self::isLocklessMember($root, $folder)) {
            return $decision;
        }
        $package = $root->package() ?? [];
        $manager = JsPackageManager::detectPackageManager($root->files, $package);
        $env = is_array($decision['env'] ?? null) ? $decision['env'] : [];

        return [
            'package_manager' => $manager,
            'install_command' => JsPackageManager::installCommand($manager, $root->files, $package, $root->projectDir),
            'build_command' => self::build($root, $folder, $manager, (string) ($decision['build_command'] ?? '')),
            'env' => $env + self::NO_BROWSER_DOWNLOADS,
            self::INSTALLS_WORKSPACE => true,
        ] + $decision;
    }

    /** @param  array<string, mixed>  $decision */
    public static function installsWorkspace(array $decision): bool
    {
        return ($decision[self::INSTALLS_WORKSPACE] ?? false) === true;
    }

    private static function isLocklessMember(ProjectContext $root, string $folder): bool
    {
        $package = $root->package();
        if ($package === null || JsPackageManager::lockfileManagers($root->files) === []) {
            return false;
        }

        return in_array($folder, JsWorkspaceMembers::directories($package, $root->projectDir), true)
            && JsPackageManager::lockfileManagers(ProjectContext::listRootFiles($root->path($folder))) === [];
    }

    private static function build(ProjectContext $root, string $folder, string $manager, string $siteBuild): string
    {
        $steps = [];
        if ($root->script('build') !== '' && self::runsWorkspacePackage($root, $folder)) {
            $steps[] = JsPackageManager::scriptCommand($manager, 'build');
        }
        $steps[] = 'cd '.escapeshellarg($folder);
        if (trim($siteBuild) !== '') {
            $steps[] = trim($siteBuild);
        }

        return implode(' && ', $steps);
    }

    /**
     * A dependency of the site taken from the workspace, by name or `workspace:`, or one pnpm's lockfile resolved for the
     * site to a workspace package (vite's docs reach packages/vite through the root's overrides).
     */
    private static function runsWorkspacePackage(ProjectContext $root, string $folder): bool
    {
        $site = ProjectContext::readPackageJson($root->path($folder)) ?? [];
        $members = array_values(array_diff(JsWorkspaceMembers::directories($root->package() ?? [], $root->projectDir), [$folder]));
        $names = self::memberNames($root, $members);
        foreach (['dependencies', 'devDependencies'] as $section) {
            foreach (is_array($site[$section] ?? null) ? $site[$section] : [] as $name => $spec) {
                if (in_array($name, $names, true) || (is_string($spec) && str_starts_with(trim($spec), self::WORKSPACE_PROTOCOL))) {
                    return true;
                }
            }
        }

        return self::pnpmLinksMember(self::pnpmImporter($root, $folder), $members);
    }

    /**
     * @param  list<string>  $members
     * @return list<string>
     */
    private static function memberNames(ProjectContext $root, array $members): array
    {
        $names = [];
        foreach ($members as $dir) {
            $name = ProjectContext::readPackageJson($root->path($dir))['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** The site's entry under the lockfile's `importers:`, '' without one. */
    private static function pnpmImporter(ProjectContext $root, string $folder): string
    {
        $lock = (string) $root->contents('pnpm-lock.yaml');
        $pattern = '/^importers:\n(?:.*\n)*?  '.preg_quote($folder, '/').':\n((?:    .*\n|\s*\n)*)/m';

        return preg_match($pattern, $lock, $m) === 1 ? $m[1] : '';
    }

    /**
     * A member linked directly (`link:../packages/vite`) or as the peer a dependency was resolved with (`(vite@packages+vite)`).
     *
     * @param  list<string>  $members
     */
    private static function pnpmLinksMember(string $importer, array $members): bool
    {
        foreach ($members as $dir) {
            if (str_contains($importer, 'link:../'.$dir."\n") || str_contains($importer, '@'.str_replace('/', '+', $dir).')')) {
                return true;
            }
        }

        return false;
    }
}
