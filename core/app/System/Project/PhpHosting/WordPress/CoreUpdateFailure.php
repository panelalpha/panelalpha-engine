<?php

namespace App\System\Project\PhpHosting\WordPress;

use Throwable;

/**
 * Why a `wp core update` failed when it says only "Download failed.", in the site's language: the address WP-CLI
 * downloaded is asked for again from the site's own PHP, and what wordpress.org refuses it with is told. Best effort:
 * an address that answers, or a check that cannot run, adds nothing.
 */
final class CoreUpdateFailure
{
    private const PACKAGE_URL = '~https://(?:[a-z0-9-]+\.)*wordpress\.org/[\w./-]+?\.zip~i';

    private const PROBE_TIMEOUT = 15;

    public function __construct(private WpCli $cli) {}

    /** A line to append to the failed update's $message; '' when there is nothing to tell. */
    public function explain(string $message): string
    {
        if (preg_match(self::PACKAGE_URL, $message, $match) !== 1) {
            return '';
        }
        try {
            $status = $this->status($match[0]);
        } catch (Throwable) {
            return '';
        }
        if ($status === null || $status < 400) {
            return '';
        }

        return "\n".($status === 404
            ? "wordpress.org has no {$match[0]} (HTTP 404): this version is not published in the site's language, or not yet."
            : "wordpress.org refused {$match[0]} with HTTP {$status}.");
    }

    /** The HTTP status $url answers the site with; null when it gave none. */
    private function status(string $url): ?int
    {
        $script = '$probe = wp_remote_head('.var_export($url, true).", ['timeout' => ".self::PROBE_TIMEOUT.", 'redirection' => 3]);\n"
            .'echo "\nHTTP ", (int) wp_remote_retrieve_response_code($probe), "\n";';
        $result = $this->cli->run(['eval', $script, '--skip-plugins', '--skip-themes']);

        return $result['exit_code'] === 0 && preg_match('/^HTTP (\d{3})\s*\z/m', $result['stdout'], $match) === 1
            ? (int) $match[1]
            : null;
    }
}
