<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use RuntimeException;

/**
 * The one-time setup file PanelAlpha Migrator imports from wp-content on its next load: destination mode, no mode
 * buttons, and a token of one migration, so two migrations never accept each other's chunks. The plugin deletes the
 * file and only then stores the token in its `panelalpha_migrator_token` option. The caller does the disk I/O.
 */
final class MigratorDestinationConfig
{
    /** The file's name in wp-content, as the plugin looks for it. */
    public const SETUP_FILE = 'panelalpha-migrator-setup.php';

    /** The WordPress option the plugin keeps the imported token in. */
    public const TOKEN_OPTION = 'panelalpha_migrator_token';

    private const TOKEN_PATTERN = '/^[a-f0-9]{64}$/';

    /** 64 hex characters, the only token format the plugin accepts. */
    public static function newToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** The migration's own token when it already holds a valid one (a resumed run), else a fresh one. */
    public static function tokenFor(?string $current): string
    {
        return is_string($current) && preg_match(self::TOKEN_PATTERN, $current) === 1 ? $current : self::newToken();
    }

    /** The setup file's body carrying the given token. */
    public static function setupFileBody(string $token): string
    {
        if (preg_match(self::TOKEN_PATTERN, $token) !== 1) {
            throw new RuntimeException('A migrator token must be 64 lowercase hex characters.');
        }

        return "<?php\n\nreturn [\n"
            .'    \'token\' => '.var_export($token, true).",\n"
            ."    'mode' => 'destination',\n"
            ."    'showButtons' => false,\n"
            ."];\n";
    }

    /**
     * WP-CLI code that prints the SHA-256 of the token the plugin holds, so the token is never on a command line or
     * in its output. Run with the plugins loaded: loading the plugin is what imports the setup file.
     */
    public static function storedTokenHashCode(): string
    {
        return 'echo hash("sha256", (string) get_option("'.self::TOKEN_OPTION.'", ""));';
    }
}
