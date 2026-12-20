<?php

namespace App\System\Project\PhpHosting\WordPress;

/**
 * Named option operations (`wp option list|get|update`) for a PHP hosting WordPress install,
 * so siteurl, home, blogname, and blog_public are writable without their own routes.
 */
final class Options
{
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

    /**
     * The options WordPress builds its rewrite rules from. Its settings page and `wp rewrite structure` rebuild the
     * rules after writing them; a plain `option update` does not, so a change to one of these flushes them too.
     */
    private const REWRITE_OPTIONS = ['permalink_structure', 'category_base', 'tag_base'];

    /**
     * The options naming the active theme's directories. WP-CLI stores any name in them, and one no installed theme has
     * leaves the site answering 500 and later WP-CLI runs failing, so this route could not put the old one back.
     */
    private const THEME_OPTIONS = ['template', 'stylesheet'];

    /** WordPress's wp_options.option_name is varchar(191). */
    private const NAME_MAX_LENGTH = 191;

    public function __construct(
        private WpCli $cli,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $result = $this->cli->runOrFail(['option', 'list', '--format=json']);

        return JsonOutput::decodeList($result['stdout']);
    }

    /**
     * The value as stored: WP-CLI ends it with one newline of its own, and whitespace around it is part of the value.
     *
     * @return array{option: string, value: string}
     */
    public function get(string $name): array
    {
        $stdout = $this->cli->runOrFail(['option', 'get', WpCli::positional($name)])['stdout'];

        return [
            'option' => $name,
            'value' => str_ends_with($stdout, "\n") ? substr($stdout, 0, -1) : $stdout,
        ];
    }

    /**
     * The value goes JSON-encoded, so one starting with '-' is not read as a WP-CLI option. A permalink option also
     * rebuilds the rewrite rules. A name longer than the option_name column is refused (MySQL would truncate it), and
     * so is a write over an array or object option. The answer has the value WordPress stored.
     *
     * @return array{option: string, value: string, message: string}
     */
    public function set(string $name, string $value): array
    {
        if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
            throw new Exception('An option name is at most '.self::NAME_MAX_LENGTH.' characters long, the size of WordPress\'s option_name column.');
        }
        if (in_array($name, self::THEME_OPTIONS, true)) {
            $this->refuseThemeNotInstalled($name, $value);
        }
        $this->refuseStructuredValue($name);
        $argv = ['option', 'update', WpCli::positional($name), json_encode($value, self::JSON_FLAGS), '--format=json'];
        try {
            $result = $this->cli->runOrFail($argv);
        } catch (Exception $e) {
            $result = ['stdout' => $this->sameValueWrittenAlongside($name, $value, $e)];
        }
        if (in_array($name, self::REWRITE_OPTIONS, true)) {
            // --hard writes .htaccess as well (WordPress believes the webserver rewrites URLs in every WP-CLI run).
            $this->cli->runOrFail(['rewrite', 'flush', '--hard']);
        }

        // WordPress's sanitizer may store something else than was sent (blog_public "banana" is stored as "0",
        // posts_per_page "abc" as "1") or keep the old value, so the answer is what was stored, read back.
        return [
            'option' => $name,
            'value' => $this->get($name)['value'],
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * A concurrent write of the same value makes update_option() change no row and WP-CLI report "Could not update
     * option". When a read-back holds the value sent, the write is done; otherwise the original failure stands.
     *
     * @return string the message for the answer
     *
     * @throws Exception
     */
    private function sameValueWrittenAlongside(string $name, string $value, Exception $failure): string
    {
        if (! str_contains($failure->getMessage(), "Could not update option '{$name}'")) {
            throw $failure;
        }
        try {
            $stored = $this->get($name)['value'];
        } catch (\Throwable) {
            throw $failure;
        }
        if ($stored !== $value) {
            throw $failure;
        }

        return "Success: Value passed for '{$name}' option is unchanged.";
    }

    /**
     * The value is stored as text, so writing one over an option that holds an array or an object (active_plugins,
     * sidebars_widgets, a plugin's settings) would replace the structure with a string WordPress cannot read.
     * An option that does not exist yet, or one that cannot be read, is left to the write. Output a plugin printed
     * ahead of the JSON does not hide the structure.
     */
    private function refuseStructuredValue(string $name): void
    {
        $current = $this->cli->run(['option', 'get', WpCli::positional($name), '--format=json']);
        if ($current['exit_code'] !== 0) {
            return;
        }
        try {
            JsonOutput::decode($current['stdout']);
            $structured = true;
        } catch (Exception) {
            $structured = false;
        }
        if ($structured) {
            throw new Exception("Option '{$name}' holds an array or an object, and this route stores the value as text: it would replace the option with a string WordPress cannot read, so nothing was changed.");
        }
    }

    /** Checked before anything is written, with the themes and plugins left out, so a broken theme does not stop it. */
    private function refuseThemeNotInstalled(string $name, string $value): void
    {
        $installed = $value !== '' && $this->cli->run(['theme', 'is-installed', WpCli::positional($value), '--skip-themes', '--skip-plugins'])['exit_code'] === 0;
        if (! $installed) {
            throw new Exception("No installed theme is named '{$value}'; {$name} takes the directory name of an installed theme, so nothing was changed.");
        }
    }
}
