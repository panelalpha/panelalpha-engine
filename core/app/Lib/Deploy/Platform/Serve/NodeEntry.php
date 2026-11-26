<?php

namespace App\Lib\Deploy\Platform\Serve;

/**
 * The file a Node start command runs, `node [options] <file>`, followed through the package.json scripts it calls, and
 * whether a build left it where Node resolves it. A command this cannot read, such as `nest start` or a shell
 * substitution, runs no file it can name.
 */
final class NodeEntry
{
    /** `npm start`, `npm run x`, `pnpm [run] x`, `yarn [run] x`, `bun run x`: the script it calls. */
    private const SCRIPT_CALL = '/\A(?:(?:npm|pnpm|yarn)(?:\s+run)?|bun\s+run)\s+([\w:.-]+)\z/';

    /** Where `node` starts in a command: alone, after `exec`, an environment assignment or `cross-env`. */
    private const NODE = '/(?:\A|&&|;|\s)(?:exec\s+)?node((?:\s+\S+)+)/';

    /** Options that take the next word as their value. */
    private const VALUED_OPTIONS = ['-r', '--require', '--import', '--loader', '--experimental-loader', '--env-file', '--env-file-if-exists', '--title', '--inspect-port'];

    /** Options after which no file is run. */
    private const NO_FILE_OPTIONS = ['-e', '--eval', '-p', '--print', '-', '-i', '--interactive', '--test', '--run'];

    private const FILE = '~\A(?:\./)?([\w@+-][\w.@+-]*(?:/[\w.@+-]+)*)\z~';

    private const JS_EXTENSIONS = ['.js', '.mjs', '.cjs', '.ts', '.mts', '.cts'];

    private const MAX_DEPTH = 3;

    /**
     * The file $command runs with node, relative to where it runs; null when it runs none this can tell.
     *
     * @param  \Closure(string): string  $script  a package.json script's command by name, '' when there is none
     */
    public static function fileRunBy(string $command, \Closure $script, int $depth = 0): ?string
    {
        $command = trim($command);
        if (preg_match(self::SCRIPT_CALL, $command, $call) === 1) {
            $body = $script($call[1]);

            return $body === '' || $depth >= self::MAX_DEPTH ? null : self::fileRunBy($body, $script, $depth + 1);
        }

        return preg_match(self::NODE, $command, $node) === 1 ? self::fileAfterOptions(preg_split('/\s+/', trim($node[1])) ?: []) : null;
    }

    /**
     * The paths Node would load $file from, in the order it tries them.
     *
     * @return list<string>
     */
    public static function candidates(string $file): array
    {
        foreach (self::JS_EXTENSIONS as $extension) {
            if (str_ends_with($file, $extension)) {
                return [$file];
            }
        }

        return [$file, $file.'.js', $file.'.mjs', $file.'.cjs', $file.'/index.js'];
    }

    /** Where $file is in the build's application directory as Node would find it; null when it is not there. */
    public static function foundIn(BuildOutput $build, string $file): ?string
    {
        foreach (self::candidates($file) as $candidate) {
            if ($build->has($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** @param  list<string>  $words  what follows `node` */
    private static function fileAfterOptions(array $words): ?string
    {
        for ($i = 0; $i < count($words); $i++) {
            $word = $words[$i];
            if (in_array($word, self::NO_FILE_OPTIONS, true)) {
                return null;
            }
            if (in_array($word, self::VALUED_OPTIONS, true)) {
                $i++;

                continue;
            }
            if (! str_starts_with($word, '-')) {
                return preg_match(self::FILE, $word, $file) === 1 && $file[1] !== '.' ? $file[1] : null;
            }
        }

        return null;
    }
}
