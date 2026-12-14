<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * Named theme operations for a PHP hosting WordPress install.
 */
final class Themes
{
    use RunsExtensionCommands;

    /**
     * WP-CLI 2.8's `theme list` asks wordpress.org about every installed theme in turn, one request each and on every
     * run, only to flag one whose version is ahead of the directory's. The update check it has just made already holds
     * each directory theme's version, so the question is answered from there, with no request per theme. A theme the
     * update check does not know is not on wordpress.org, as the directory would have answered.
     */
    public const WPORG_VERSIONS_FROM_UPDATE_CHECK = <<<'PHP'
        WP_CLI::add_wp_hook('themes_api', static function ($result, $action, $args) {
            if ($action !== 'theme_information') {
                return $result;
            }
            $checked = get_site_transient('update_themes');
            $slug = (string) (((array) $args)['slug'] ?? '');
            if (! is_object($checked) || $slug === '') {
                return $result;
            }
            $known = $checked->response[$slug] ?? $checked->no_update[$slug] ?? null;
            if ($known === null) {
                return new WP_Error('themes_api_failed', 'Not in the update check.');
            }
            $version = ((array) $known)['new_version'] ?? null;

            return $version === null ? $result : (object) ['slug' => $slug, 'version' => (string) $version];
        }, 10, 3);
        PHP;

    public function __construct(
        private WpCli $cli,
    ) {}

    /**
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @param  string|null  $status  comma-separated statuses (active, parent, inactive); null = all
     * @return list<array<string, mixed>>
     */
    public function list(?string $fields = null, ?string $status = null): array
    {
        return $this->listWith(['theme', 'list', '--format=json', '--exec='.self::WPORG_VERSIONS_FROM_UPDATE_CHECK], $fields, $status);
    }

    /**
     * One installed theme's details. A theme that is not installed is a 404,
     * any other failure keeps the WP-CLI output.
     *
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @return array<string, mixed>
     */
    public function get(string $slug, ?string $fields = null): array
    {
        $result = $this->cli->run($this->withFields(['theme', 'get', WpCli::positional($slug), '--format=json'], $fields));
        if (($result['exit_code'] ?? 1) !== 0) {
            if (! $this->isInstalled($slug)['installed']) {
                throw new Exception("Theme '{$slug}' is not installed.", 404);
            }

            throw new Exception($this->cli->failureMessage($result));
        }

        return JsonOutput::decode($result['stdout']);
    }

    /**
     * @return array{theme: string, installed: bool}
     */
    public function isInstalled(string $slug): array
    {
        $exitCode = $this->installedExitCode(['theme', 'is-installed', WpCli::positional($slug)]);

        return [
            'theme' => $slug,
            'installed' => $exitCode === 0,
        ];
    }

    /**
     * @return array{theme: string, message: string}
     */
    public function install(string $slug, bool $force = false): array
    {
        $args = ['theme', 'install', WpCli::positional($slug)];
        if ($force) {
            $args[] = '--force';
        }

        return $this->downloadingMutation($slug, $args);
    }

    /**
     * @return array{theme: string, message: string}
     */
    public function activate(string $slug): array
    {
        $result = $this->cli->run(['theme', 'activate', WpCli::positional($slug)]);
        $message = trim($result['stdout']);
        if ($result['exit_code'] === 0) {
            // WP-CLI only warns, on stderr, when the theme is already the active one.
            return $this->mutationBody($slug, $message !== '' ? $message : "Theme '{$slug}' is already active.");
        }
        // Concurrent activations of one theme can fail mid-switch while the theme ends up active.
        if ($this->cli->run(['theme', 'is-active', $slug])['exit_code'] === 0) {
            return $this->mutationBody($slug, "Theme '{$slug}' is already active.");
        }

        throw new Exception($this->cli->failureMessage($result));
    }

    /**
     * WordPress's upgrader deletes .maintenance when it ends, so a maintenance mode that was on is put back.
     *
     * @return array{theme: string, message: string}
     */
    public function update(string $slug): array
    {
        $args = ['theme', 'update', WpCli::positional($slug)];

        return (new Maintenance($this->cli))->keptAcross(fn (array $keep): array => $this->downloadingMutation($slug, [...$args, ...$keep]));
    }

    /**
     * @return array{theme: string, message: string}
     */
    public function delete(string $slug): array
    {
        return $this->mutation($slug, ['theme', 'delete', WpCli::positional($slug)]);
    }

    /**
     * Search the public wordpress.org theme directory via WP-CLI.
     *
     * @param  string|null  $fields  comma-separated WP-CLI fields; null = the WP-CLI default set
     * @param  int|null  $perPage  results per page; null = the WP-CLI default (10)
     * @return list<array<string, mixed>>
     */
    public function search(string $term, ?string $fields = null, ?int $perPage = null): array
    {
        return $this->searchWith(['theme', 'search', WpCli::positional($term), '--format=json'], $fields, $perPage);
    }

    /**
     * @return array{theme: string, message: string}
     */
    private function mutationBody(string $slug, string $stdout): array
    {
        return [
            'theme' => $slug,
            'message' => trim($stdout),
        ];
    }
}
