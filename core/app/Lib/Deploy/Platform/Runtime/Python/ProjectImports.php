<?php

namespace App\Lib\Deploy\Platform\Runtime\Python;

/**
 * The project's own modules a Python source imports, by name or relatively, from the project root or its `src/`. A name that
 * is no file of the project is an installed package and is left out.
 */
final class ProjectImports
{
    private const FROM = '/^[ \t]*from[ \t]+(\.*)([\w.]*)[ \t]+import[ \t]+(\([^)]*\)|[^\n]*)/m';

    private const IMPORT = '/^[ \t]*import[ \t]+([^\n#]+)/m';

    /**
     * @param  string  $path  the source's own path in the project, which a relative import starts from
     * @return list<string> paths relative to the project
     */
    public static function of(string $projectDir, string $path, string $source): array
    {
        $files = [];
        foreach (self::modules($path, $source) as $module) {
            foreach ([$module.'.py', $module.'/__init__.py'] as $file) {
                if (is_file($projectDir.'/'.$file)) {
                    $files[$file] = true;
                }
            }
        }

        return array_keys($files);
    }

    /** @return list<string> the paths, less `.py`, each import may name */
    private static function modules(string $path, string $source): array
    {
        $modules = [];
        preg_match_all(self::IMPORT, $source, $imports);
        foreach ($imports[1] as $names) {
            foreach (self::names($names) as $name) {
                array_push($modules, ...self::fromTheRoots(str_replace('.', '/', $name)));
            }
        }
        preg_match_all(self::FROM, $source, $imports, PREG_SET_ORDER);
        foreach ($imports as [, $dots, $package, $names]) {
            $package = str_replace('.', '/', $package);
            $bases = $dots === '' ? self::fromTheRoots($package) : [self::join(self::ancestor($path, strlen($dots)), $package)];
            foreach ($bases as $base) {
                $modules[] = $base;
                foreach (self::names($names) as $name) {
                    $modules[] = self::join($base, $name);
                }
            }
        }

        return $modules;
    }

    /** @return list<string> the names in `a, b as c` or `(a, b)` */
    private static function names(string $list): array
    {
        $list = (string) preg_replace('/#[^\n]*/', '', $list);
        preg_match_all('/(?:^|[,(])\s*([\w.]+)/', $list, $names);

        return $names[1];
    }

    /** @return list<string> */
    private static function fromTheRoots(string $module): array
    {
        return [$module, 'src/'.$module];
    }

    /** The directory $levels dots of a relative import name, seen from the source at $path. */
    private static function ancestor(string $path, int $levels): string
    {
        $directory = dirname($path, $levels);

        return $directory === '.' ? '' : $directory;
    }

    private static function join(string $directory, string $name): string
    {
        return trim($directory.'/'.$name, '/');
    }
}
