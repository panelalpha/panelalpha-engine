<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * WP-CLI writes wp-config.php in place, so a write the disk or inode limit stops leaves it empty and the site down for
 * good. A command that writes it first copies it beside itself, and a copy that cannot be written stops the command
 * before anything changed. A failed run that changed the file puts the copy back; a finished one removes it.
 */
final class ConfigWriteGuard
{
    /** The `wp config` subcommands that write wp-config.php. */
    private const WRITING = ['set', 'delete', 'create', 'shuffle-salts'];

    /** Not served as text: a copy a killed run leaves behind runs as PHP like wp-config.php does. */
    private const KEPT_NAME = '/.wp-config-kept-';

    /**
     * The `--exec` that guards the run, or none for a command that does not write wp-config.php.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    public static function execFor(array $args): array
    {
        $words = array_values(array_filter($args, static fn (string $arg): bool => ! str_starts_with($arg, '-')));
        if (($words[0] ?? '') !== 'config' || ! in_array($words[1] ?? '', self::WRITING, true)) {
            return [];
        }

        return ['--exec='.self::code('config '.$words[1])];
    }

    /**
     * Plain PHP for whichever PHP runs WP-CLI. It hooks around the command, as `--exec` runs before WP-CLI knows the
     * install's path; `after_invoke` runs only when the command returned, a failure exits before it.
     */
    private static function code(string $command): string
    {
        return sprintf(
            '$paConfigKept = null; $paConfigDone = false;'
            .' WP_CLI::add_hook(%1$s, static function () use (&$paConfigKept): void {'
            .' $file = \WP_CLI\Utils\locate_wp_config(); if (! is_string($file) || ! is_file($file)) { return; }'
            .' $kept = dirname($file) . %3$s . getmypid() . ".php"; $mask = umask(0077); $copied = @copy($file, $kept); umask($mask); clearstatcache();'
            .' if (! $copied || @filesize($kept) !== @filesize($file)) { $why = (string) (error_get_last()["message"] ?? ""); @unlink($kept); WP_CLI::error(%4$s . $why); }'
            .' @chmod($kept, fileperms($file) & 0777); @chown($kept, fileowner($file)); @chgrp($kept, filegroup($file));'
            .' $paConfigKept = [$file, $kept]; });'
            .' WP_CLI::add_hook(%2$s, static function () use (&$paConfigDone): void { $paConfigDone = true; });'
            .' register_shutdown_function(static function () use (&$paConfigKept, &$paConfigDone): void {'
            .' if ($paConfigKept === null) { return; } list($file, $kept) = $paConfigKept;'
            .' if (! $paConfigDone && @md5_file($file) !== @md5_file($kept)) {'
            .' $why = (string) (error_get_last()["message"] ?? "");'
            .' if (@rename($kept, $file)) { fwrite(STDERR, %5$s . (preg_match("/quota|errno=122/i", $why) === 1 ? " (" . $why . ")" : "") . "\n"); }'
            .' return; }'
            .' @unlink($kept); });',
            var_export('before_invoke:'.$command, true),
            var_export('after_invoke:'.$command, true),
            var_export(self::KEPT_NAME, true),
            var_export('wp-config.php could not be copied before the change, so nothing was changed: ', true),
            var_export('wp-config.php was put back as it was before the change', true),
        );
    }
}
