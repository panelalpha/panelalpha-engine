<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * Named plugin operations for a PHP hosting WordPress install.
 */
final class Plugins
{
    use RunsExtensionCommands;

    private const WITHOUT_LOADING = ['--skip-plugins', '--skip-themes'];

    public function __construct(
        private WpCli $cli,
    ) {}

    /**
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @param  string|null  $status  comma-separated statuses (active, inactive, must-use, ...); null = all
     * @return list<array<string, mixed>>
     */
    public function list(?string $fields = null, ?string $status = null): array
    {
        return $this->listWith(['plugin', 'list', '--format=json'], $fields, $status);
    }

    /**
     * One installed plugin's details. A plugin that is not installed is a 404,
     * any other failure keeps the WP-CLI output. WP-CLI's `plugin get` does not
     * see a must-use plugin, which the list shows: its row from the list is it.
     *
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @return array<string, mixed>
     */
    public function get(string $slug, ?string $fields = null): array
    {
        $result = $this->cli->run($this->withFields(['plugin', 'get', WpCli::positional($slug), '--format=json'], $fields));
        if (($result['exit_code'] ?? 1) !== 0) {
            if ($this->installedExitCode(['plugin', 'is-installed', WpCli::positional($slug)]) !== 0) {
                return $this->mustUse($slug, $fields) ?? throw new Exception("Plugin '{$slug}' is not installed.", 404);
            }

            throw new Exception($this->cli->failureMessage($result));
        }

        return JsonOutput::decode($result['stdout']);
    }

    /**
     * @return array{plugin: string, installed: bool}
     */
    public function isInstalled(string $slug): array
    {
        $exitCode = $this->installedExitCode(['plugin', 'is-installed', WpCli::positional($slug)]);

        return [
            'plugin' => $slug,
            'installed' => $exitCode === 0,
        ];
    }

    /**
     * {@see isInstalled()} as the API answers it: WP-CLI's `is-installed` does not see a must-use plugin, which the list
     * shows, so the item said `installed` false for a row the list returned. The engine's own checks keep
     * {@see isInstalled()}: what they look for is a regular plugin of that name.
     *
     * @return array{plugin: string, installed: bool}
     */
    public function installedOrMustUse(string $slug): array
    {
        $installed = $this->isInstalled($slug);

        return $installed['installed'] ? $installed : ['plugin' => $slug, 'installed' => $this->mustUse($slug) !== null];
    }

    /**
     * $version picks a release of a plugin directory slug; $activate activates the plugin once it is installed.
     *
     * @return array{plugin: string, message: string}
     */
    public function install(string $slug, bool $force = false, ?string $version = null, bool $activate = false): array
    {
        $args = ['plugin', 'install', WpCli::positional($slug)];
        if ($version !== null) {
            $args[] = '--version='.$version;
        }
        if ($force) {
            $args[] = '--force';
        }
        if ($activate) {
            $args[] = '--activate';
        }

        // A staged ZIP is installed from the disk, past the cache.
        return str_contains($slug, '/') ? $this->mutation($slug, $args) : $this->downloadingMutation($slug, $args);
    }

    /**
     * @return array{plugin: string, message: string}
     */
    public function activate(string $slug): array
    {
        return $this->unlessMustUse($slug, fn (): array => $this->mutation($slug, ['plugin', 'activate', WpCli::positional($slug)]));
    }

    /**
     * WordPress's own Deactivate, which runs the plugin's deactivation hook. A plugin that breaks the site when loaded
     * fails it, so it is deactivated again without loading any plugin; if that fails too, the first failure is kept.
     *
     * @return array{plugin: string, message: string}
     */
    public function deactivate(string $slug): array
    {
        return $this->unlessMustUse($slug, fn (): array => $this->deactivated($slug));
    }

    /**
     * @return array{plugin: string, message: string}
     */
    private function deactivated(string $slug): array
    {
        $args = ['plugin', 'deactivate', WpCli::positional($slug)];
        $result = $this->cli->run($args);
        if ($result['exit_code'] === 0) {
            return $this->mutationBody($slug, $result['stdout']);
        }

        $withoutLoading = $this->cli->run([...$args, ...self::WITHOUT_LOADING]);
        if ($withoutLoading['exit_code'] === 0) {
            return $this->mutationBody($slug, $withoutLoading['stdout']);
        }

        throw new Exception($this->cli->failureMessage($result));
    }

    /**
     * WordPress's upgrader deletes .maintenance when it ends, so a maintenance mode that was on is put back.
     *
     * @return array{plugin: string, message: string}
     */
    public function update(string $slug): array
    {
        $args = ['plugin', 'update', WpCli::positional($slug)];

        return $this->unlessMustUse(
            $slug,
            fn (): array => (new Maintenance($this->cli))->keptAcross(fn (array $keep): array => $this->downloadingMutation($slug, [...$args, ...$keep])),
        );
    }

    /**
     * WordPress's own Delete: the plugin is deactivated and its uninstall runs before its files go, so it leaves no
     * dropin or constant behind and can drop its settings. A slug that is not installed was already deleted. A plugin
     * whose uninstall fails, such as one that breaks the site when loaded, has its files deleted without loading any
     * plugin, and the answer says its uninstall did not run.
     *
     * @return array{plugin: string, message: string}
     */
    public function delete(string $slug): array
    {
        $uninstall = $this->cli->run(['plugin', 'uninstall', WpCli::positional($slug), '--deactivate']);
        if ($uninstall['exit_code'] === 0) {
            return $this->mutationBody($slug, $uninstall['stdout']);
        }

        if (! $this->isInstalledWithoutLoading($slug)) {
            if ($this->mustUse($slug) !== null) {
                throw self::mustUseRefusal($slug, 'deleted');
            }

            return ['plugin' => $slug, 'message' => "Plugin '{$slug}' is not installed, so nothing was deleted."];
        }

        return $this->deleteWithoutUninstall($slug, $uninstall);
    }

    /**
     * WP-CLI does not see a must-use plugin outside the list, so once WP-CLI has failed the slug is looked up and a
     * must-use plugin is refused as such.
     *
     * @param  callable(): array{plugin: string, message: string}  $change
     * @return array{plugin: string, message: string}
     */
    private function unlessMustUse(string $slug, callable $change): array
    {
        // Its 422 would otherwise start the must-use lookup: a slug WP-CLI would read as an option runs nothing.
        WpCli::positional($slug);
        try {
            return $change();
        } catch (Exception $e) {
            if ($e->httpStatus === 422 && $this->mustUse($slug) !== null) {
                throw self::mustUseRefusal($slug, 'changed');
            }

            throw $e;
        }
    }

    private static function mustUseRefusal(string $slug, string $what): Exception
    {
        return new Exception(
            "Plugin '{$slug}' is a must-use plugin: WordPress loads it from wp-content/mu-plugins whatever its status, and it cannot be {$what} here.",
            409,
        );
    }

    /**
     * The list's row of the must-use plugin $slug, or null when there is none or the list cannot be read.
     *
     * @return array<string, mixed>|null
     */
    private function mustUse(string $slug, ?string $fields = null): ?array
    {
        $named = $fields === null || in_array('name', explode(',', $fields), true);
        $args = ['plugin', 'list', '--format=json', '--status=must-use'];
        if ($fields !== null) {
            $args[] = '--fields='.($named ? $fields : 'name,'.$fields);
        }
        try {
            $result = $this->cli->run($args);
            $rows = $result['exit_code'] === 0 ? JsonOutput::decodeList($result['stdout']) : [];
        } catch (\Throwable) {
            return null;
        }
        foreach ($rows as $row) {
            if (($row['name'] ?? null) === $slug) {
                return $named ? $row : array_diff_key($row, ['name' => true]);
            }
        }

        return null;
    }

    private function isInstalledWithoutLoading(string $slug): bool
    {
        return $this->installedExitCode(['plugin', 'is-installed', WpCli::positional($slug), ...self::WITHOUT_LOADING]) === 0;
    }

    /**
     * @param  array{exit_code: int, stdout: string, stderr: string}  $uninstall
     * @return array{plugin: string, message: string}
     */
    private function deleteWithoutUninstall(string $slug, array $uninstall): array
    {
        // A plugin that breaks the site when loaded is usually still active (its own deactivation failed with the
        // uninstall), and WP-CLI does not delete an active plugin: it is deactivated first without loading any
        // plugin, so its files can go and no missing plugin stays in `active_plugins`. An inactive one
        // answers success; a failure here is left to the delete, whose reason the answer keeps.
        $this->cli->run(['plugin', 'deactivate', WpCli::positional($slug), ...self::WITHOUT_LOADING]);
        $this->cli->runOrFail(['plugin', 'delete', WpCli::positional($slug), ...self::WITHOUT_LOADING]);

        return [
            'plugin' => $slug,
            'message' => "Plugin '{$slug}' was deleted, but its uninstall did not run: ".$this->cli->failureMessage($uninstall),
        ];
    }

    /**
     * Search the public wordpress.org plugin directory via WP-CLI.
     *
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @param  int|null  $perPage  results per page; null = the WP-CLI default (10)
     * @return list<array<string, mixed>>
     */
    public function search(string $term, ?string $fields = null, ?int $perPage = null): array
    {
        return $this->searchWith(['plugin', 'search', WpCli::positional($term), '--format=json'], $fields, $perPage);
    }

    /**
     * @return array{plugin: string, message: string}
     */
    private function mutationBody(string $slug, string $stdout): array
    {
        return [
            'plugin' => $slug,
            'message' => trim($stdout),
        ];
    }
}
