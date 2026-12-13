<?php

namespace App\Lib\Deploy\Checkout;

/**
 * The engine's block of Engine Artifacts in `.git/info/exclude`, never `.gitignore`, so they stay
 * uncommitted and survive a forced pull's `clean -fd`; everything outside the markers is the client's, kept as is.
 */
final class CheckoutExclude
{
    public const BEGIN = '# >>> panelalpha-engine';

    public const END = '# <<< panelalpha-engine';

    private const NOTE = '# Engine Artifacts, rewritten by PanelAlpha Engine on every deploy. Edits here are lost.';

    /** Heads the untracked paths that appeared while a deploy ran: its build output and the files it generated. */
    public const WRITTEN_BY_DEPLOY = '# Written by a deploy:';

    /**
     * @param  list<string>  $patterns  gitignore patterns, one per line
     * @param  list<string>  $writtenByDeploy  checkout-relative paths, a directory with its trailing slash
     */
    public static function render(array $patterns, array $writtenByDeploy = []): string
    {
        $patterns = array_values(array_unique($patterns));
        $written = array_values(array_diff(array_unique(array_map(self::anchoredPath(...), $writtenByDeploy)), $patterns));
        $lines = [self::BEGIN, self::NOTE, ...$patterns, ...($written === [] ? [] : [self::WRITTEN_BY_DEPLOY, ...$written]), self::END];

        return implode("\n", $lines)."\n";
    }

    /**
     * The paths $existing's engine block lists under {@see WRITTEN_BY_DEPLOY}, checkout-relative as
     * {@see render()} took them; empty without a block.
     *
     * @return list<string>
     */
    public static function writtenByDeploy(string $existing): array
    {
        $pattern = '/^'.preg_quote(self::BEGIN, '/').'\n(.*?)^'.preg_quote(self::END, '/').'$/ms';
        if (preg_match($pattern, $existing, $block) !== 1) {
            return [];
        }

        $paths = [];
        $listed = false;
        foreach (explode("\n", $block[1]) as $line) {
            if ($line === self::WRITTEN_BY_DEPLOY) {
                $listed = true;
            } elseif ($listed && str_starts_with($line, '/') && strlen($line) > 1) {
                $paths[] = (string) preg_replace('/\\\\(.)/', '$1', substr($line, 1));
            }
        }

        return $paths;
    }

    /**
     * $existing with its engine block replaced by $block, or with $block
     * appended when it has none.
     */
    public static function merge(string $existing, string $block): string
    {
        $pattern = '/^'.preg_quote(self::BEGIN, '/').'\n.*?^'.preg_quote(self::END, '/').'(?:\n|$)/ms';
        if (preg_match($pattern, $existing) === 1) {
            return preg_replace_callback($pattern, static fn (): string => $block, $existing, 1);
        }

        if ($existing === '') {
            return $block;
        }

        return $existing.(str_ends_with($existing, "\n") ? "\n" : "\n\n").$block;
    }

    /**
     * A checkout-relative path as a pattern matching only that path: the leading slash keeps a line from
     * starting with `#` or `!`, and glob characters are escaped so `[api]` is no character class.
     */
    public static function anchoredPath(string $relative): string
    {
        return '/'.preg_replace('/([\\\\*?\[\]])/', '\\\\$1', ltrim($relative, '/'));
    }
}
