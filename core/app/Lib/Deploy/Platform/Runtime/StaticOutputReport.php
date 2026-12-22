<?php

namespace App\Lib\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Probes\AstroPages;

/**
 * What a static build actually left behind when the predicted `<output>/index.html` is not there: the files
 * the build wrote, where the project keeps its own index.html, and what a static site needs. It goes to the
 * deploy log, not the failure line, which stays one sentence because Monitoring groups failures by it.
 */
final class StaticOutputReport
{
    /** Names listed before the rest are counted: a bundler's output is dozens of files. */
    private const MAX_NAMES = 6;

    /** Where a project's own page sits when it is not in the build output: the root, then the usual source dirs. */
    private const PAGE_DIRS = ['', 'public', 'src', 'www', 'site', 'app'];

    /**
     * One log line: what the build wrote, what the project has instead, and what a static site needs.
     *
     * $pagesNote replaces the sentences about a hand-written index.html when the project builds its pages from
     * sources instead ({@see AstroPages::noPagesNote()}): it names where the pages are and what to change, which no
     * checkout index.html can say.
     *
     * @param  list<string>  $written  names the build left in the output directory, in any order
     * @param  callable(string): bool  $has  whether the project has that file, relative to its root
     */
    public static function describe(string $output, array $written, bool $outputExists, callable $has, ?string $pagesNote = null): string
    {
        $written = self::names($written);
        $sentences = [$output === '.'
            ? 'The project has no index.html at its root.'
            : self::produced($output, $written, $outputExists)];

        if ($pagesNote !== null) {
            $sentences[] = $pagesNote;

            return implode(' ', $sentences);
        }

        $page = $output === '.' ? null : self::pageDir($has);
        if ($page !== null) {
            $sentences[] = 'The project keeps its own index.html in '.self::where($page).', not in '.$output.'/.';
        } elseif ($output !== '.') {
            $sentences[] = 'The project has no index.html outside '.$output.'/ either.';
        }

        $sentences[] = $output === '.'
            ? 'A static site needs an index.html at the project root: build one into the checkout, or deploy the project with a strategy that runs its own server.'
            : 'Nothing in '.$output.'/ can be served as a static site: build the page\'s index.html into '.$output.'/, or deploy the project with a strategy that runs its own server.';

        return implode(' ', $sentences);
    }

    /**
     * The directory of the project's own index.html, '' for its root, when it is outside the build output.
     *
     * @param  callable(string): bool  $has
     */
    private static function pageDir(callable $has): ?string
    {
        foreach (self::PAGE_DIRS as $dir) {
            if ($has($dir === '' ? 'index.html' : $dir.'/index.html')) {
                return $dir;
            }
        }

        return null;
    }

    /** @param  list<string>  $written */
    private static function produced(string $output, array $written, bool $outputExists): string
    {
        if (! $outputExists) {
            return 'The build created no '.$output.'/.';
        }
        if ($written === []) {
            return 'The build left '.$output.'/ empty.';
        }
        $shown = array_slice($written, 0, self::MAX_NAMES);
        $more = count($written) - count($shown);
        $list = $output.'/'.implode(', '.$output.'/', $shown);

        return 'The build wrote '.$list.($more > 0 ? ' and '.$more.' more' : '').', but no index.html.';
    }

    /** @param  list<string>  $names */
    private static function names(array $names): array
    {
        $names = array_values(array_unique(array_filter(
            array_map('trim', $names),
            static fn (string $name): bool => $name !== '' && $name !== '.' && $name !== '..' && $name !== '.git'
        )));
        sort($names);

        return $names;
    }

    private static function where(string $dir): string
    {
        return $dir === '' ? 'the project root' : $dir.'/';
    }
}
