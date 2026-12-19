<?php

namespace App\Lib\Deploy\Source;

use App\System\Privileged\AccountFiles;

/**
 * Locates the project root in an extracted archive: its only subdirectory when it holds nothing else, else itself.
 * Listed as the account via {@see topLevelArgv()}, since core cannot read ~/.panelalpha.
 */
class ProjectArchive
{
    /**
     * The top level of $dir as `<type> <name>` records, NUL-terminated, where
     * type is find's `%y` letter (`d` directory, `f` file, `l` link, ...).
     *
     * @return list<string>
     */
    public static function topLevelArgv(AccountFiles $account, string $dir): array
    {
        return $account->listEntryTypes($dir);
    }

    /**
     * @param  string  $listing  the output of {@see topLevelArgv()} for $dir
     */
    public static function findSingleDir(string $dir, string $listing): ?string
    {
        $found = null;
        foreach (explode("\0", $listing) as $record) {
            if ($record === '') {
                continue;
            }
            [$type, $name] = array_pad(explode(' ', $record, 2), 2, '');
            if ($name === '' || $name === '.DS_Store') {
                continue;
            }
            if ($type !== 'd' || $found !== null) {
                return null;
            }
            $found = rtrim($dir, '/').'/'.$name;
        }

        return $found;
    }

    public static function resolveProjectRoot(string $dir, string $listing): string
    {
        return self::findSingleDir($dir, $listing) ?? $dir;
    }

    /**
     * The folder {@see findSingleDir()} will find once the archive is unpacked, read from its member names before
     * anything is; null when the archive keeps its own root. `\` counts as a separator, so a zip made on Windows is
     * seen with the folders unzip makes of it.
     *
     * @param  list<string>  $members
     */
    public static function singleFolderOf(array $members): ?string
    {
        $found = null;
        foreach ($members as $member) {
            $parts = self::components($member);
            if ($parts === [] || $parts[0] === '.DS_Store') {
                continue;
            }
            $isFolder = count($parts) > 1 || str_ends_with(str_replace('\\', '/', $member), '/');
            if (! $isFolder || ($found !== null && $found !== $parts[0])) {
                return null;
            }
            $found = $parts[0];
        }

        return $found;
    }

    /**
     * $paths that lie below $folder, relative to it, as they are once the folder is unwrapped.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function below(string $folder, array $paths): array
    {
        $below = [];
        foreach ($paths as $path) {
            $parts = self::components($path);
            if (count($parts) > 1 && $parts[0] === $folder) {
                $below[] = implode('/', array_slice($parts, 1)).(str_ends_with($path, '/') ? '/' : '');
            }
        }

        return $below;
    }

    /** @return list<string> */
    private static function components(string $path): array
    {
        return array_values(array_filter(
            explode('/', str_replace('\\', '/', $path)),
            static fn (string $part): bool => $part !== '' && $part !== '.'
        ));
    }
}
