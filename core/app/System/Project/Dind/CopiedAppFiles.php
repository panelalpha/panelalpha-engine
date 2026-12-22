<?php

namespace App\System\Project\Dind;

use App\System\Project\Dind as DindProject;

/**
 * Files an application wrote with the source's database login (Matomo's config/config.ini.php) arrive in a
 * copy as they were, so the copy would sign in to the source's database. Each file of the checkout, and of the
 * ~/.panelalpha a recipe keeps its settings in, holding the source's database password gets this project's login
 * and address instead, rewritten as the account.
 */
final class CopiedAppFiles
{
    private const TIMEOUT_SECONDS = 300;

    /** Where a recipe keeps what a redeploy must not wipe, and how a file there is named in the log. */
    private const CONFIG_DIRECTORY = '.panelalpha';

    /**
     * $1 the checkout, $2 what a file must hold one of, a line each, then sed arguments. Regular files only, never
     * through a link, below 1 MiB, outside .git and node_modules; each file changed is printed relative to the checkout.
     */
    private const REWRITE = 'root=$(cd -- "$1" 2>/dev/null && pwd -P) || exit 0; needle=$2; shift 2; '
        .'find "$root" \( -name .git -o -name node_modules \) -prune -o -type f -size -1025k -print '
        .'| while IFS= read -r f; do grep -qF -e "$needle" -- "$f" 2>/dev/null || continue; '
        .'sed -i "$@" -- "$f" && printf "%s\n" "${f#"$root"/}"; done';

    public function __construct(private DindProject $project) {}

    /**
     * @return list<string> the files rewritten, relative to the checkout, one of ~/.panelalpha named from the home
     */
    public function repointFrom(CopiedFrom $source): array
    {
        $from = $source->appDatabase();
        $to = AppDatabase::credentialsOf($this->project->userModel());
        if ($from === null || $to === null || $from['password'] === '') {
            return [];
        }
        $arguments = self::sedArguments(self::replacements($from, $to, $this->hosts($source)));
        if ($arguments === []) {
            return [];
        }

        $logger = $this->project->shell()->logger();
        try {
            $rewritten = $this->rewrite($from['password'], $arguments);
        } catch (\Throwable $e) {
            $logger?->warn('Could not point the copied application files at this project\'s database: '.trim($e->getMessage()));

            return [];
        }
        if ($rewritten !== []) {
            $logger?->info('Pointed the copied application files at this project\'s database: '.implode(', ', $rewritten));
        }

        return $rewritten;
    }

    /**
     * A database beside the application's keeps its password in a copy, under a new name, so a file that names its
     * database or user gets only the names changed, each file in one pass over all of them: a new name can hold an old
     * one. A name mapped to itself is left alone, also where it holds another. Longest first, so a name that starts
     * another is not taken for it.
     * A failure is thrown, not logged: the old names still sign in, to the source's database.
     *
     * @param  array<string, string>  $names  source database or user => this project's
     * @return list<string> the files rewritten, relative to the checkout, one of ~/.panelalpha named from the home
     */
    public function renameDatabaseLogins(array $names): array
    {
        $names = self::renames($names);
        if ($names === []) {
            return [];
        }

        $rewritten = $this->rewrite(self::changing($names), self::sedArguments($names));
        if ($rewritten !== []) {
            $this->project->shell()->logger()?->info('Pointed the copied application files at this project\'s databases: '.implode(', ', $rewritten));
        }

        return $rewritten;
    }

    /**
     * @param  string  $needle  one or more values, a line each
     * @param  list<string>  $sedArguments
     * @return list<string> the files holding one of them, rewritten
     */
    private function rewrite(string $needle, array $sedArguments): array
    {
        $rewritten = [];
        foreach ($this->roots() as $root => $shownAs) {
            $output = $this->project->shell()->execAsUserQuiet(self::command($root, $needle, $sedArguments), [], self::TIMEOUT_SECONDS);
            foreach (array_filter(array_map('trim', explode("\n", $output))) as $file) {
                $rewritten[] = $shownAs.$file;
            }
        }

        return $rewritten;
    }

    /** @return array<string, string> each directory searched => what its files are named under */
    private function roots(): array
    {
        return [
            rtrim($this->project->userAppDirPath(), '/') => '',
            rtrim($this->project->homeDirPath(), '/').'/'.self::CONFIG_DIRECTORY => '~/'.self::CONFIG_DIRECTORY.'/',
        ];
    }

    /**
     * The names to look for, longest first, so a name that starts another is not replaced inside it; none when none
     * changes.
     *
     * @param  array<string, string>  $names
     * @return array<string, string>
     */
    public static function renames(array $names): array
    {
        $names = array_filter($names, static fn (int|string $from): bool => (string) $from !== '', ARRAY_FILTER_USE_KEY);
        if (self::changing($names) === '') {
            return [];
        }
        uksort($names, static fn (int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a) ?: strcmp((string) $a, (string) $b));

        return $names;
    }

    /**
     * What a file must hold for a rename to concern it: each name that changes, a line each.
     *
     * @param  array<string, string>  $names
     */
    public static function changing(array $names): string
    {
        return implode("\n", array_keys(array_filter($names, static fn (string $to, int|string $from): bool => (string) $from !== $to, ARRAY_FILTER_USE_BOTH)));
    }

    /**
     * @param  list<string>  $sedArguments
     * @return list<string>
     */
    public static function command(string $projectDir, string $needle, array $sedArguments): array
    {
        return ['sh', '-c', self::REWRITE, 'sh', $projectDir, $needle, ...$sedArguments];
    }

    /**
     * The source's password, database and user names, and host, against this project's; a value equal on both
     * sides is left out.
     *
     * @param  array{database: string, username: string, password: string}  $from
     * @param  array{database: string, username: string, password: string}  $to
     * @param  array{0: string, 1: string}|null  $hosts
     * @return array<string, string>
     */
    public static function replacements(array $from, array $to, ?array $hosts): array
    {
        $pairs = [
            $from['password'] => $to['password'],
            $from['username'] => $to['username'],
            $from['database'] => $to['database'],
        ];
        if ($hosts !== null) {
            $pairs[$hosts[0]] = $hosts[1];
        }

        return array_filter($pairs, static fn (string $value, int|string $key): bool => (string) $key !== '' && (string) $key !== $value, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Every pair replaced literally in one pass, the earlier pair first: each value found becomes a marker of its own
     * before any marker becomes its new value, so a new value holding another pair's old one is not replaced again.
     *
     * @param  array<string, string>  $replacements
     * @return list<string>
     */
    public static function sedArguments(array $replacements): array
    {
        $found = [];
        $replaced = [];
        foreach (array_keys($replacements) as $i => $from) {
            $marker = "@@pa-copied-{$i}@@";
            array_push($found, '-e', 's/'.self::literalPattern((string) $from).'/'.$marker.'/g');
            array_push($replaced, '-e', 's/'.$marker.'/'.self::literalReplacement($replacements[$from]).'/g');
        }

        return [...$found, ...$replaced];
    }

    /** A basic regular expression matching $value and nothing else. */
    private static function literalPattern(string $value): string
    {
        return (string) preg_replace('~[\\\\/.*\[^$]~', '\\\\$0', $value);
    }

    private static function literalReplacement(string $value): string
    {
        return (string) preg_replace('~[\\\\/&]~', '\\\\$0', $value);
    }

    /** @return array{0: string, 1: string}|null the source's public host and this project's */
    private function hosts(CopiedFrom $source): ?array
    {
        $from = (string) parse_url((string) $source->publicUrl(), PHP_URL_HOST);
        $to = (string) parse_url((string) Networking::publicUrlOf($this->project->userModel()), PHP_URL_HOST);

        return $from !== '' && $to !== '' && $from !== $to ? [$from, $to] : null;
    }
}
