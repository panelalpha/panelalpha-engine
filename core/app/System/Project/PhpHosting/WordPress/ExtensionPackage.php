<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Exceptions\ProblemException;
use ZipArchive;

/**
 * A plugin or theme ZIP as WordPress installs it: one top folder, which becomes the slug, holding the plugin's main
 * file or the theme's style.css with its header.
 */
final class ExtensionPackage
{
    public const PLUGIN = 'plugin';

    public const THEME = 'theme';

    /** WordPress reads a header from a file's first 8 KB. */
    private const HEADER_BYTES = 8192;

    /** Folders macOS adds to a ZIP it makes; WordPress ignores them too. */
    private const IGNORED_TOP_ENTRIES = ['__MACOSX'];

    private const SLUG = '~\A[A-Za-z0-9_][A-Za-z0-9_.-]*\z~';

    private function __construct(
        public readonly string $slug,
        public readonly ?string $version,
    ) {}

    /**
     * @param  self::PLUGIN|self::THEME  $kind
     *
     * @throws ProblemException 422 on $field when the file is no such package
     */
    public static function read(string $zipPath, string $kind, string $field): self
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw self::invalid($field, "The {$field} is not a ZIP archive.");
        }

        try {
            $names = self::entryNames($zip);
            $slug = self::topFolder($names, $kind, $field);
            $header = $kind === self::PLUGIN
                ? self::pluginHeader($zip, $names, $slug)
                : self::themeHeader($zip, $slug);
        } finally {
            $zip->close();
        }

        if ($header === null) {
            throw self::invalid($field, $kind === self::PLUGIN
                ? "The {$field} holds no plugin: no PHP file directly in {$slug}/ has a Plugin Name header."
                : "The {$field} holds no theme: {$slug}/style.css is missing or has no Theme Name header.");
        }

        return new self($slug, self::headerValue($header, 'Version'));
    }

    /** @return list<string> */
    private static function entryNames(ZipArchive $zip): array
    {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (is_string($name)) {
                $names[] = str_replace('\\', '/', $name);
            }
        }

        return $names;
    }

    /** @param  list<string>  $names */
    private static function topFolder(array $names, string $kind, string $field): string
    {
        $tops = [];
        $loose = false;
        foreach ($names as $name) {
            $parts = explode('/', ltrim($name, '/'), 2);
            if (in_array($parts[0], self::IGNORED_TOP_ENTRIES, true)) {
                continue;
            }
            $loose = $loose || count($parts) === 1;
            $tops[$parts[0]] = true;
        }

        if ($loose || count($tops) !== 1) {
            throw self::invalid($field, "The {$field} must hold a single folder with the {$kind} in it, as WordPress expects of a {$kind} ZIP.");
        }

        $slug = (string) array_key_first($tops);
        if (preg_match(self::SLUG, $slug) !== 1) {
            throw self::invalid($field, "The folder in the {$field}, '{$slug}', is not a {$kind} slug WordPress would install.");
        }

        return $slug;
    }

    /** @param  list<string>  $names */
    private static function pluginHeader(ZipArchive $zip, array $names, string $slug): ?string
    {
        foreach ($names as $name) {
            if (preg_match('~\A'.preg_quote($slug, '~').'/[^/]+\.php\z~', $name) !== 1) {
                continue;
            }
            $head = self::head($zip, $name);
            if (self::headerValue($head, 'Plugin Name') !== null) {
                return $head;
            }
        }

        return null;
    }

    private static function themeHeader(ZipArchive $zip, string $slug): ?string
    {
        $head = self::head($zip, $slug.'/style.css');

        return self::headerValue($head, 'Theme Name') !== null ? $head : null;
    }

    private static function head(ZipArchive $zip, string $name): string
    {
        $head = $zip->getFromName($name, self::HEADER_BYTES);

        return is_string($head) ? str_replace("\r", "\n", $head) : '';
    }

    /** As WordPress's get_file_data() reads a header line. */
    private static function headerValue(string $head, string $header): ?string
    {
        if (preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*'.preg_quote($header, '/').':(.*)$/mi', $head, $match) !== 1) {
            return null;
        }
        $value = trim((string) preg_replace('/\s*(?:\*\/|\?>).*/', '', $match[1]));

        return $value !== '' ? $value : null;
    }

    private static function invalid(string $field, string $message): ProblemException
    {
        return ProblemException::one($field, $field.'_not_a_package', $message);
    }
}
