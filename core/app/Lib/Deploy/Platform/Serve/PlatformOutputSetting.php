<?php

namespace App\Lib\Deploy\Platform\Serve;

use App\Lib\Deploy\AccountHomeRead;
use App\Lib\Deploy\Platform\TomlTable;

/**
 * The folder a repository already tells another platform its static build is in: `outputDirectory` in `vercel.json`, or
 * `publish` under `[build]` in `netlify.toml`, below that table's `base`. It is the folder looked at first, never a
 * folder served without the build having written its index.html.
 */
final class PlatformOutputSetting
{
    public const VERCEL = 'vercel.json';

    public const NETLIFY = 'netlify.toml';

    /** A relative folder: plain names, no way out of the application. */
    private const FOLDER = '~\A[A-Za-z0-9_@.+/-]+\z~';

    private function __construct(
        public readonly string $directory,
        public readonly string $file,
    ) {}

    /** The setting in $appDir, Vercel's first; null when neither file names a folder inside the application. */
    public static function read(string $appDir): ?self
    {
        $dir = rtrim($appDir, '/');

        return self::fromVercel(AccountHomeRead::contents($dir.'/'.self::VERCEL))
            ?? self::fromNetlify(AccountHomeRead::contents($dir.'/'.self::NETLIFY));
    }

    public function describe(): string
    {
        $setting = $this->file === self::VERCEL ? 'outputDirectory' : '[build] publish';

        return "the folder {$this->file} names in {$setting}";
    }

    private static function fromVercel(string|false $json): ?self
    {
        $config = $json === false ? null : json_decode($json, true);
        $output = is_array($config) ? ($config['outputDirectory'] ?? null) : null;

        return self::of($output, self::VERCEL);
    }

    private static function fromNetlify(string|false $toml): ?self
    {
        $build = $toml === false ? null : TomlTable::body($toml, 'build');
        if ($build === null) {
            return null;
        }
        $publish = self::tomlString($build, 'publish');
        $base = self::tomlString($build, 'base');
        $baseFolder = $base === null ? '' : self::folder($base);

        return $publish === null || $baseFolder === null ? null : self::of(BuildOutput::under($baseFolder, $publish), self::NETLIFY);
    }

    private static function tomlString(string $table, string $key): ?string
    {
        return preg_match('/^[ \t]*'.$key.'[ \t]*=[ \t]*(["\'])([^"\'\n]*)\1/m', $table, $matches) === 1 ? $matches[2] : null;
    }

    private static function of(mixed $directory, string $file): ?self
    {
        $folder = self::folder($directory);

        return $folder === null || $folder === '' ? null : new self($folder, $file);
    }

    private static function folder(mixed $directory): ?string
    {
        if (! is_string($directory) || preg_match(self::FOLDER, $directory) !== 1 || str_starts_with($directory, '/')) {
            return null;
        }
        $parts = array_values(array_filter(explode('/', $directory), static fn (string $part): bool => $part !== '' && $part !== '.'));

        return in_array('..', $parts, true) ? null : implode('/', $parts);
    }
}
