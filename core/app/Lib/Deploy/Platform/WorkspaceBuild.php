<?php

namespace App\Lib\Deploy\Platform;

use App\Lib\Deploy\Platform\Runtime\JsPackageManager;
use App\Lib\Deploy\Platform\Runtime\JsWorkspaceMembers;

/**
 * A script run across a JS workspace for an application that does not serve the workspace's documentation: a member
 * whose folder names a site ({@see LibraryDocsSite::namesSiteFolder()}) and that a site generator claims is left out.
 * npm, Yarn 1 and Bun leave nothing out of a workspace whose `workspaces` patterns its members cannot be listed from.
 */
final class WorkspaceBuild
{
    /** @param  list<array{directory: string, name: string, label: string}>  $skipped */
    private function __construct(
        public readonly string $command,
        public readonly array $skipped
    ) {}

    public static function of(ProjectContext $root, string $packageManager, string $script): self
    {
        $package = $root->package() ?? [];
        $members = self::memberPackages($root, JsWorkspaceMembers::directories($package, $root->projectDir));
        $sites = self::docsSites($root, $members);
        if ($sites === [] || ($packageManager !== 'pnpm' && ! JsWorkspaceMembers::listsEveryMember($package))) {
            return new self(JsPackageManager::workspacesScriptCommand($packageManager, $script), []);
        }
        $kept = array_values(array_diff(array_map('strval', array_keys($members)), array_column($sites, 'directory')));

        return new self(
            JsPackageManager::workspacesScriptCommandWithout($packageManager, $script, $kept, array_column($sites, 'name')),
            $sites
        );
    }

    /** The log line naming what was left out, null when nothing was. */
    public function describe(): ?string
    {
        if ($this->skipped === []) {
            return null;
        }
        $named = array_map(
            static fn (array $site): string => $site['name'].' in '.$site['directory'].'/ ('.$site['label'].')',
            $this->skipped
        );

        return 'Leaving the documentation site out of the workspace build, as the application does not serve it: '.implode(', ', $named);
    }

    /**
     * @param  list<string>  $directories
     * @return array<string, string> member directory => package name, '' without one
     */
    private static function memberPackages(ProjectContext $root, array $directories): array
    {
        $members = [];
        foreach ($directories as $directory) {
            $package = ProjectContext::readPackageJson($root->path($directory));
            if ($package !== null) {
                $members[$directory] = is_string($package['name'] ?? null) ? trim($package['name']) : '';
            }
        }

        return $members;
    }

    /**
     * @param  array<string, string>  $members
     * @return list<array{directory: string, name: string, label: string}>
     */
    private static function docsSites(ProjectContext $root, array $members): array
    {
        $sites = [];
        foreach ($members as $directory => $name) {
            $directory = (string) $directory;
            $hit = $name !== '' && LibraryDocsSite::namesSiteFolder($directory) ? LibraryDocsSite::siteIn($root, $directory) : null;
            if ($hit !== null) {
                $sites[] = [
                    'directory' => $directory,
                    'name' => $name,
                    'label' => (string) ($hit['decision']['label'] ?? $hit['manifest']->label),
                ];
            }
        }

        return $sites;
    }
}
