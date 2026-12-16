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
     * WordPress switches to a theme without loading it, so one whose PHP fails would take the site and every later
     * WP-CLI call down: it is refused before the switch, as a plugin that fails is. A switch that fails because the
     * active theme fails is made again without loading it, so such a theme can still be left and then deleted.
     *
     * @return array{theme: string, message: string}
     */
    public function activate(string $slug): array
    {
        $args = ['theme', 'activate', WpCli::positional($slug)];
        $this->refuseIfItBreaksTheSite($slug);
        $result = $this->cli->run($args);
        if ($result['exit_code'] === 0) {
            return $this->activated($slug, $result);
        }
        // Concurrent activations of one theme can fail mid-switch while the theme ends up active.
        if ($this->cli->run(['theme', 'is-active', $slug])['exit_code'] === 0) {
            return $this->mutationBody($slug, "Theme '{$slug}' is already active.");
        }
        $withoutActiveTheme = $this->cli->run([...$args, '--skip-themes']);
        if ($withoutActiveTheme['exit_code'] === 0) {
            return $this->activated($slug, $withoutActiveTheme);
        }

        throw new Exception($this->cli->failureMessage($result));
    }

    /**
     * WP-CLI only warns, on stderr, when the theme is already the active one.
     *
     * @param  array{exit_code: int, stdout: string, stderr: string}  $result
     * @return array{theme: string, message: string}
     */
    private function activated(string $slug, array $result): array
    {
        $message = trim($result['stdout']);

        return $this->mutationBody($slug, $message !== '' ? $message : "Theme '{$slug}' is already active.");
    }

    /**
     * WordPress is loaded as if $slug were active, its parent included. A failure is the theme's only when WordPress
     * loads without any theme; any other is left to the switch, which reports it.
     */
    private function refuseIfItBreaksTheSite(string $slug): void
    {
        $previewed = $this->cli->run(['theme', 'is-installed', $slug, '--exec='.self::previewing($slug)]);
        if ($previewed['exit_code'] === 0) {
            return;
        }
        if ($this->cli->run(['theme', 'is-installed', $slug, '--skip-themes'])['exit_code'] !== 0) {
            return;
        }

        throw new Exception("Theme '{$slug}' was not activated: WordPress fails when it loads the theme.\n".$this->cli->failureMessage($previewed));
    }

    /** Run by WP-CLI before WordPress loads: the options naming the active theme read as $slug and its parent. */
    public static function previewing(string $slug): string
    {
        $theme = var_export($slug, true);

        return "WP_CLI::add_wp_hook('pre_option_stylesheet', static function () { return {$theme}; });"
            ." WP_CLI::add_wp_hook('pre_option_template', static function () { return function_exists('wp_get_theme') ? wp_get_theme({$theme})->get_template() : false; });";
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
