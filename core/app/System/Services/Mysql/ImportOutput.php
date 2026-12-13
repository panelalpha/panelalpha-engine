<?php

namespace App\System\Services\Mysql;

/**
 * What sites-db hands back from an import: the first of the client's warnings and how many it printed. Nothing else of
 * the client's output leaves sites-db, so a dump's own SELECT does not reach the task log.
 */
final readonly class ImportOutput
{
    /** How much of one warning the task log keeps. */
    private const LINE_MAX = 300;

    /** @param list<string> $warnings */
    public function __construct(
        public array $warnings,
        public int $warningCount,
    ) {}

    public static function parse(string $output): self
    {
        $warnings = [];
        $count = 0;
        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if (preg_match('/^warnings (\d+)$/', $line, $m) === 1) {
                $count = (int) $m[1];
            } elseif (str_starts_with($line, 'Warning (Code ')) {
                $warnings[] = mb_strimwidth(mb_scrub($line, 'UTF-8'), 0, self::LINE_MAX, '…');
            }
        }

        return new self($warnings, max($count, count($warnings)));
    }
}
