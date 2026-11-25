<?php

namespace App\Lib\Deploy\Platform\Probes;

/**
 * A JS or TS config read as text, without running it. A key counts where it applies to every build of the config's own
 * object: not commented out, not inside a string, not one side of `?:`, `&&`, `||` or `??`, not in an `if`, `else`,
 * loop or `switch` block, and found under exactly the keys of its path, so a plugin's or an integration's options
 * (`plugins: [x({ outDir })]`, `adapter: node({ ... })`) are not the config's.
 */
final class JsConfigText
{
    private const OPENERS = ['(' => true, '[' => true, '{' => true];

    private const CLOSERS = [')' => true, ']' => true, '}' => true];

    private const BLOCK_KEYWORDS = ['if', 'for', 'while', 'switch', 'catch', 'with'];

    private const NOT_CALLEES = ['return', 'typeof', 'await', 'void', 'yield', 'in', 'of', 'case', 'new', 'delete', 'else'];

    /** After these a `/` starts a regular expression, not a division. */
    private const BEFORE_REGEX = '(,=:[!&|?{};+-*%<>~^';

    private function __construct(
        public readonly string $code,
        private readonly string $skeleton,
    ) {}

    public static function of(string $source): self
    {
        return new self(...self::scan($source));
    }

    /** $source with its comments blanked; strings, a URL's `//` among them, are kept. */
    public static function withoutComments(string $source): string
    {
        return self::of($source)->code;
    }

    /**
     * The matches of $pattern, groups as strings, that start in the config's own object under $path.
     *
     * @param  list<string>  $path
     * @return list<array<int|string, string>>
     */
    public function ownMatches(string $pattern, array $path = []): array
    {
        preg_match_all($pattern, $this->code, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        $found = [];
        foreach ($matches as $match) {
            $offset = $match[0][1];
            if ($this->isCode($offset) && $this->keyPath($offset) === $path) {
                $found[] = array_map(static fn (array $group): string => $group[0], $match);
            }
        }

        return $found;
    }

    /** @return array{0: string, 1: string} the code without comments, and that code with string and regex contents blanked too */
    private static function scan(string $source): array
    {
        $code = $source;
        $skeleton = $source;
        $length = strlen($source);
        $i = 0;
        while ($i < $length) {
            $char = $source[$i];
            $next = $source[$i + 1] ?? '';
            if ($char === '/' && ($next === '/' || $next === '*')) {
                $end = self::commentEnd($source, $i, $next === '*');
                self::blank($code, $i, $end);
                self::blank($skeleton, $i, $end);
                $i = $end;
            } elseif ($char === '"' || $char === "'" || $char === '`') {
                $end = self::stringEnd($source, $i);
                self::blank($skeleton, $i + 1, $end - 1);
                $i = $end;
            } elseif ($char === '/' && ($end = self::regexEnd($source, $skeleton, $i)) !== null) {
                self::blank($skeleton, $i + 1, $end - 1);
                $i = $end;
            } else {
                $i++;
            }
        }

        return [$code, $skeleton];
    }

    private static function commentEnd(string $source, int $start, bool $block): int
    {
        $end = $block ? strpos($source, '*/', $start + 2) : strpos($source, "\n", $start);
        if ($end === false) {
            return strlen($source);
        }

        return $block ? $end + 2 : $end;
    }

    /** Just past the quote closing the string opened at $start; a `'` or `"` string ends at its line too. */
    private static function stringEnd(string $source, int $start): int
    {
        $quote = $source[$start];
        $length = strlen($source);
        for ($i = $start + 1; $i < $length; $i++) {
            if ($source[$i] === '\\') {
                $i++;
            } elseif ($source[$i] === $quote) {
                return $i + 1;
            } elseif ($source[$i] === "\n" && $quote !== '`') {
                return $i;
            }
        }

        return $length;
    }

    /** Just past the flags of the regular expression opened at $start, or null when that `/` divides. */
    private static function regexEnd(string $source, string $skeleton, int $start): ?int
    {
        $before = self::lastCodeChar($skeleton, $start - 1);
        if ($before >= 0 && ! str_contains(self::BEFORE_REGEX, $skeleton[$before]) && ! self::endsWithWord($skeleton, $before, 'return')) {
            return null;
        }
        $inClass = false;
        $length = strlen($source);
        for ($i = $start + 1; $i < $length && $source[$i] !== "\n"; $i++) {
            if ($source[$i] === '\\') {
                $i++;
            } elseif ($source[$i] === '[' || $source[$i] === ']') {
                $inClass = $source[$i] === '[';
            } elseif ($source[$i] === '/' && ! $inClass) {
                return $i + 1 + strspn($source, 'dgimsuvy', $i + 1);
            }
        }

        return null;
    }

    private static function blank(string &$text, int $from, int $to): void
    {
        for ($i = $from; $i < $to; $i++) {
            if ($text[$i] !== "\n") {
                $text[$i] = ' ';
            }
        }
    }

    private function isCode(int $offset): bool
    {
        return ($this->skeleton[$offset] ?? '') === $this->code[$offset];
    }

    /**
     * The keys whose values enclose $offset, outermost first; null when a condition decides whether it applies.
     *
     * @return ?list<string>
     */
    private function keyPath(int $offset): ?array
    {
        $path = [];
        $at = $offset;
        while (($open = $this->enclosingOpener($at)) !== null) {
            $owner = $this->ownerOf($open);
            if ($owner === false) {
                return null;
            }
            if ($owner !== null) {
                array_unshift($path, $owner);
            }
            $at = $open;
        }

        return $path;
    }

    private function enclosingOpener(int $at): ?int
    {
        $depth = 0;
        for ($i = $at - 1; $i >= 0; $i--) {
            $char = $this->skeleton[$i];
            if (isset(self::CLOSERS[$char])) {
                $depth++;
            } elseif (isset(self::OPENERS[$char]) && $depth-- === 0) {
                return $i;
            }
        }

        return null;
    }

    /** The key whose value the bracket at $open is, null when it is the config's own level, false under a condition. */
    private function ownerOf(int $open): string|false|null
    {
        $end = self::lastCodeChar($this->skeleton, $open - 1);
        if ($this->skeleton[$open] === '{' && $end >= 0 && $this->skeleton[$end] === ')') {
            return $this->ownerOfBlock($end);
        }
        if ($this->skeleton[$open] === '(' && $this->endsCallee($end)) {
            $end = $this->beforeCallee($end);
        }

        return $this->ownerBefore($end);
    }

    /** A `{` after `)`: an `if`/loop body is conditional, a function body takes the owner of the function. */
    private function ownerOfBlock(int $closingParen): string|false|null
    {
        $openParen = $this->matchingOpener($closingParen);
        $nameEnd = self::lastCodeChar($this->skeleton, $openParen - 1);
        $name = $this->wordEndingAt($nameEnd);
        if (in_array($name, self::BLOCK_KEYWORDS, true)) {
            return false;
        }
        if ($name === '' || $name === 'function') {
            return $this->ownerBefore($this->beforeWords($nameEnd));
        }
        $before = self::lastCodeChar($this->skeleton, $nameEnd - strlen($name));
        if ($this->wordEndingAt($before) === 'function') {
            return $this->ownerBefore($this->beforeWords($before));
        }

        return $before < 0 || $this->skeleton[$before] === '{' || $this->skeleton[$before] === ',' ? $name : null;
    }

    private function ownerBefore(int $end): string|false|null
    {
        if ($end < 0) {
            return null;
        }
        $char = $this->skeleton[$end];
        $previous = $end > 0 ? $this->skeleton[$end - 1] : '';

        return match (true) {
            $char === '>' && $previous === '=' => $this->ownerBefore($this->beforeArrowParameters(self::lastCodeChar($this->skeleton, $end - 2))),
            $char === '?', $char === '&' && $previous === '&', $char === '|' && $previous === '|' => false,
            $char === ':' => $this->keyBefore($end) ?? false,
            $this->wordEndingAt($end) === 'else' => false,
            default => null,
        };
    }

    /** The key a `:` at $colon ends, when it ends one: an identifier or a quoted name right after `{` or `,`. */
    private function keyBefore(int $colon): ?string
    {
        [$name, $start] = $this->nameEndingAt(self::lastCodeChar($this->skeleton, $colon - 1));
        $before = self::lastCodeChar($this->skeleton, $start - 1);
        $afterOpening = $before < 0 || $this->skeleton[$before] === '{' || $this->skeleton[$before] === ',';

        return $name !== '' && $afterOpening ? $name : null;
    }

    /** @return array{0: string, 1: int} the identifier or quoted name ending at $end, and where it starts */
    private function nameEndingAt(int $end): array
    {
        if ($end < 0) {
            return ['', 0];
        }
        $quote = $this->skeleton[$end];
        if ($quote === '"' || $quote === "'") {
            $start = strrpos(substr($this->skeleton, 0, $end), $quote);

            return $start === false ? ['', 0] : [substr($this->code, $start + 1, $end - $start - 1), $start];
        }
        $name = $this->wordEndingAt($end);

        return [$name, $end - strlen($name) + 1];
    }

    /** Before the parameters of an arrow function whose `=>` follows $end: `(a, b)`, `a`, or `(a): Type`. */
    private function beforeArrowParameters(int $end): int
    {
        if ($end >= 0 && $this->skeleton[$end] !== ')') {
            $end = self::lastCodeChar($this->skeleton, $end - strlen($this->wordEndingAt($end)));
            if ($end >= 0 && $this->skeleton[$end] === ':') {
                $end = self::lastCodeChar($this->skeleton, $end - 1);
            }
        }
        if ($end >= 0 && $this->skeleton[$end] === ')') {
            $end = self::lastCodeChar($this->skeleton, $this->matchingOpener($end) - 1);
        }

        return $this->wordEndingAt($end) === 'async' ? self::lastCodeChar($this->skeleton, $end - 5) : $end;
    }

    private function endsCallee(int $end): bool
    {
        if ($end < 0) {
            return false;
        }
        $char = $this->skeleton[$end];
        if ($char === ')' || $char === ']') {
            return true;
        }
        $word = $this->wordEndingAt($end);

        return $word !== '' && ! in_array($word, self::NOT_CALLEES, true) && ! in_array($word, self::BLOCK_KEYWORDS, true);
    }

    /** Before a callee ending at $end: `name`, `a.b.c`, `x(...)`, `a?.b`, `new X`. */
    private function beforeCallee(int $end): int
    {
        while ($end >= 0) {
            if ($this->skeleton[$end] === ')' || $this->skeleton[$end] === ']') {
                $end = self::lastCodeChar($this->skeleton, $this->matchingOpener($end) - 1);

                continue;
            }
            $word = $this->wordEndingAt($end);
            if ($word === '' || in_array($word, self::NOT_CALLEES, true)) {
                return $end;
            }
            $end = self::lastCodeChar($this->skeleton, $end - strlen($word));
            if ($end < 0 || $this->skeleton[$end] !== '.') {
                return $this->wordEndingAt($end) === 'new' ? self::lastCodeChar($this->skeleton, $end - 3) : $end;
            }
            $end = self::lastCodeChar($this->skeleton, $end - ($end > 0 && $this->skeleton[$end - 1] === '?' ? 2 : 1));
        }

        return $end;
    }

    /** Before `function`, `async` and the like ending at $end. */
    private function beforeWords(int $end): int
    {
        while (in_array($this->wordEndingAt($end), ['function', 'async'], true)) {
            $end = self::lastCodeChar($this->skeleton, $end - strlen($this->wordEndingAt($end)));
        }

        return $end;
    }

    private function matchingOpener(int $closer): int
    {
        $depth = 0;
        for ($i = $closer; $i >= 0; $i--) {
            $char = $this->skeleton[$i];
            if (isset(self::CLOSERS[$char])) {
                $depth++;
            } elseif (isset(self::OPENERS[$char]) && --$depth === 0) {
                return $i;
            }
        }

        return 0;
    }

    private function wordEndingAt(int $end): string
    {
        if ($end < 0) {
            return '';
        }
        preg_match('/[A-Za-z0-9_$]+$/', substr($this->skeleton, max(0, $end - 63), min(64, $end + 1)), $m);

        return $m[0] ?? '';
    }

    private static function endsWithWord(string $text, int $end, string $word): bool
    {
        $start = $end - strlen($word) + 1;

        return $start >= 0 && substr($text, $start, strlen($word)) === $word
            && ($start === 0 || preg_match('/[A-Za-z0-9_$]/', $text[$start - 1]) !== 1);
    }

    private static function lastCodeChar(string $text, int $from): int
    {
        for ($i = $from; $i >= 0; $i--) {
            if (! ctype_space($text[$i])) {
                return $i;
            }
        }

        return -1;
    }
}
