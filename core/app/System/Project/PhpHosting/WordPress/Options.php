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
     * rules after writing them; a plain `option update` does not, so pretty permalinks answered 404 until something
     * flushed them, and .htaccess never got the rules.
     */
    private const REWRITE_OPTIONS = ['permalink_structure', 'category_base', 'tag_base'];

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
     * @return array{option: string, value: string}
     */
    public function get(string $name): array
    {
        $result = $this->cli->runOrFail(['option', 'get', WpCli::positional($name)]);

        return [
            'option' => $name,
            'value' => trim($result['stdout']),
        ];
    }

    /**
     * The value goes JSON-encoded, so one starting with '-' is stored as sent
     * rather than read as a WP-CLI option. A permalink option also rebuilds the rewrite rules.
     *
     * @return array{option: string, value: string, message: string}
     */
    public function set(string $name, string $value): array
    {
        $result = $this->cli->runOrFail([
            'option', 'update', WpCli::positional($name), json_encode($value, self::JSON_FLAGS), '--format=json',
        ]);
        if (in_array($name, self::REWRITE_OPTIONS, true)) {
            // --hard writes .htaccess as well (WordPress believes the webserver rewrites URLs in every WP-CLI run).
            $this->cli->runOrFail(['rewrite', 'flush', '--hard']);
        }

        return [
            'option' => $name,
            'value' => $value,
            'message' => trim($result['stdout']),
        ];
    }
}
