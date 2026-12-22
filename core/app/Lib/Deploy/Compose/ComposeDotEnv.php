<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\EnvFile;

/**
 * An env file as Compose itself reads it for interpolation, which takes more than {@see EnvFile} writes: `KEY: value`,
 * a second variable after a closing quote, octal escapes. The checks of a compose file go by these values.
 *
 * A `$` is left in a value unresolved, and {@see ComposeInterpolation} then takes the value as unknown.
 */
final class ComposeDotEnv
{
    private const BLANK = '(?:[ \t\x0B\f\r]|\xC2[\x85\xA0])';

    private const BETWEEN = '/\G(?:'.self::BLANK.'|\n|#[^\n]*)*+/';

    private const KEY = '/\G(?:export[ \t\n\f\r]+)?([^=:\n]*)([=:\n]|\z)/';

    private const KEY_NAME = '/^[A-Za-z0-9_.\-\[\]\x80-\xFF]+$/D';

    private const TRAILING = '/'.self::BLANK.'+\z/';

    private const QUOTED = [
        "'" => '/\G\'((?:\\\\.|[^\'\\\\])*+)\'/s',
        '"' => '/\G"((?:\\\\.|[^"\\\\])*+)"/s',
    ];

    private const ESCAPES = ['a' => "\x07", 'b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t", 'v' => "\v", '\\' => '\\'];

    /** @return array<string, string> a line Compose refuses is passed over */
    public static function variables(string $contents): array
    {
        $contents = str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents;
        $variables = [];
        $at = 0;
        while (($at += self::lengthOf(self::BETWEEN, $contents, $at)) < strlen($contents)) {
            preg_match(self::KEY, $contents, $m, 0, $at);
            $key = self::trimmed($m[1]);
            $at += strlen($m[0]);
            if ($m[2] !== '=' && $m[2] !== ':') {
                continue;
            }
            [$value, $next] = self::value($contents, $at);
            if ($value !== null && preg_match(self::KEY_NAME, $key) === 1) {
                $variables[$key] = $value;
                $at = $next;

                continue;
            }
            $at += strcspn($contents, "\n", $at);
        }

        return $variables;
    }

    /** @return array{0: ?string, 1: int} the value and where it ends; null for a quote that never closes */
    private static function value(string $contents, int $at): array
    {
        $at += self::lengthOf('/\G'.self::BLANK.'*+/', $contents, $at);
        $quote = $contents[$at] ?? '';
        if (! isset(self::QUOTED[$quote])) {
            $line = substr($contents, $at, strcspn($contents, "\n", $at));

            return [self::trimmed(explode(' #', $line, 2)[0]), $at + strlen($line)];
        }
        if (preg_match(self::QUOTED[$quote], $contents, $m, 0, $at) !== 1) {
            return [null, $at];
        }
        $text = str_replace('\\'.$quote, $quote, $m[1]);

        return [$quote === '"' ? self::unescaped($text) : $text, $at + strlen($m[0])];
    }

    private static function unescaped(string $text): string
    {
        return (string) preg_replace_callback(
            '/\\\\(?:([abfnrtv\\\\])|0([0-9]{0,3}))/',
            static fn (array $m): string => isset($m[2]) ? self::octal($m[2]) : self::ESCAPES[$m[1]],
            $text
        );
    }

    /** `\0` and three octal digits is a character; anything else only loses the 0. */
    private static function octal(string $digits): string
    {
        return preg_match('/^[0-3][0-7]{2}$/D', $digits) === 1 ? mb_chr((int) octdec($digits), 'UTF-8') : '\\'.$digits;
    }

    private static function trimmed(string $text): string
    {
        return (string) preg_replace(self::TRAILING, '', $text);
    }

    private static function lengthOf(string $pattern, string $contents, int $at): int
    {
        return preg_match($pattern, $contents, $m, 0, $at) === 1 ? strlen($m[0]) : 0;
    }
}
