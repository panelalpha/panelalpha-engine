<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Models\User;

/**
 * Engine must-use plugin for one-time panelalpha_sso tokens, the file DinD WordPress ships in its image.
 * PHP hosting installs get no bake, so SSO copies it into the install's mu-plugins before returning a login URL.
 */
final class MustUsePlugin implements EnsuresMustUsePlugin
{
    public const RELATIVE_PATH = 'wp-content/mu-plugins/panelalpha-app.php';

    /**
     * Runs before WordPress loads and mends, in place, a must-use plugin copy that takes every PHP CLI run for its own
     * script, which keeps WP-CLI from running.
     */
    public const MEND_ON_LOAD = <<<'PHP'
        $f = rtrim((string) (WP_CLI::get_runner()->config['path'] ?? ''), '/') . '/wp-content/mu-plugins/panelalpha-app.php';
        $c = is_file($f) ? (string) file_get_contents($f) : '';
        $n = str_replace("if (PHP_SAPI === 'cli') {", "if (PHP_SAPI === 'cli' && (get_included_files()[0] ?? '') === __FILE__) {", $c);
        if ($n !== $c && is_writable($f)) { file_put_contents($f, $n); }
        PHP;

    /**
     * Runs before WordPress loads in every WP-CLI run and tells WordPress that the webserver rewrites URLs: WP-CLI has
     * no webserver, so WordPress takes mod_rewrite for missing and never writes its rules to .htaccess, and every pretty
     * permalink (/shop/, /sample-page/) answers 404 on Apache. And rules WP-CLI regenerates (`wp rewrite structure`,
     * `wp rewrite flush`, a plugin's activation) are written to .htaccess too, as WordPress's own settings page does.
     * The must-use plugin does the same in a web request.
     */
    public const WEBSERVER_CONTEXT_ON_LOAD = <<<'PHP'
        WP_CLI::add_wp_hook('got_rewrite', '__return_true');
        WP_CLI::add_wp_hook('got_url_rewrite', '__return_true');
        $pa_htaccess = static function () {
            if (! is_multisite()) {
                require_once ABSPATH . 'wp-admin/includes/misc.php';
                save_mod_rewrite_rules();
            }
        };
        WP_CLI::add_wp_hook('add_option_rewrite_rules', $pa_htaccess);
        WP_CLI::add_wp_hook('update_option_rewrite_rules', $pa_htaccess);
        PHP;

    /** Set before WordPress loads in a WP-CLI run of a site served over HTTPS; see {@see webserverContext()}. */
    public const HTTPS_ON_LOAD = "\$_SERVER['HTTPS'] = 'on';\n";

    public function __construct(
        private User $user,
    ) {}

    /**
     * What a WP-CLI run is told before WordPress loads: {@see WEBSERVER_CONTEXT_ON_LOAD}, and for a project whose main
     * domain is served over HTTPS that the request came over HTTPS, as a visitor's does. Without a request WordPress
     * keeps the scheme the site was saved with, so a site saved as http:// that visitors reach over https sent the
     * cron run a WP-CLI command spawns to http://<site>/wp-cron.php: the front answered 301, the run never happened,
     * and its lock kept visits from spawning cron for a minute.
     */
    public static function webserverContext(?User $user): string
    {
        try {
            $https = $user?->getMainDomain()?->sslEnabled() ?? false;
        } catch (\Throwable) {
            // Only a hint for URLs WordPress builds: a run whose project cannot be read goes on without it.
            $https = false;
        }

        return ($https ? self::HTTPS_ON_LOAD : '').self::WEBSERVER_CONTEXT_ON_LOAD;
    }

    public function sourcePath(): string
    {
        return resource_path(
            'sources/github.com/wordpress/wordpress/files/wp-content/mu-plugins/panelalpha-app.php'
        );
    }

    /**
     * Ensure the engine MU plugin is present under the WordPress install root.
     */
    public function ensure(string $installRoot): void
    {
        $source = $this->sourcePath();
        if (! is_file($source)) {
            throw new Exception('Engine must-use plugin source is missing.', 500);
        }

        $contents = file_get_contents($source);
        if ($contents === false) {
            throw new Exception('Engine must-use plugin source is unreadable.', 500);
        }

        $installRoot = rtrim($installRoot, '/');
        $muDir = $installRoot.'/wp-content/mu-plugins';
        $dest = $installRoot.'/'.self::RELATIVE_PATH;

        $files = $this->user->project()->fileManager();
        if (! $files->exists($muDir)) {
            $files->mkdir($muDir, parents: true);
        }
        $files->putContents($dest, $contents);
    }
}
