<?php

namespace App\Lib\Mail;

use App\System\EnginePaths;
use App\System\Services\Exim;

/**
 * The deliveries Exim failed, read from its main log on the host (`logs/exim`, the mail container's /var/log/exim4).
 *
 * A message Exim cannot deliver ends in a `**` line: the remote refused the recipient, the address does not route, or
 * Exim gave up after retrying for too long. The bounce it then writes goes to the sender, and for the engine's own
 * `*.panelalpha.direct` sending name that bounce is dropped on purpose ({@see Exim::OWN_SENDER_ROUTER}),
 * so this log is the only place the failure shows. Only what the log line says is returned: never a message body.
 */
final class EximFailureLog
{
    public const DEFAULT_LIMIT = 100;

    public const MAX_LIMIT = 1000;

    /** How far back a read without `since` looks. */
    public const DEFAULT_WINDOW_SECONDS = 7 * 86400;

    public const LOG_READABLE = 'readable';

    /** No main log yet: the mail container still writes inside itself (not recreated since the update), or mail is off. */
    public const LOG_MISSING = 'missing';

    /** The log is there and core may not read it. */
    public const LOG_UNREADABLE = 'unreadable';

    public const STATUS_FAILED = 'failed';

    /** Exim retried for longer than its retry rules allow and gave the message up. */
    public const STATUS_GIVEN_UP = 'given_up';

    private const MAIN_LOG = 'mainlog';

    /** How much older than its failure a message's arrival can be, with a day to spare for queue runs. */
    private const ARRIVAL_LOOKBACK_SECONDS = 5 * 86400;

    private const ID = '[0-9A-Za-z]{6}-[0-9A-Za-z]{6,11}-[0-9A-Za-z]{2,4}';

    /** A quoted part of a local part, as Exim keeps it in a sender: `"a b"`, `"a\"b"`. */
    private const QUOTED = '"(?:[^"\\\\]|\\\\.)*"';

    /** An address as one token: quoted parts may hold spaces. */
    private const ADDRESS = '(?:'.self::QUOTED.'|[^\s"])+';

    /** What Exim writes when it stops retrying an address, rather than being refused it. */
    private const GIVEN_UP_REASONS = [
        'retry timeout exceeded',
        'retry time not reached for any host after a long failure period',
    ];

    public function __construct(private readonly string $dir = EnginePaths::ENGINE_DIR.'/logs/exim') {}

    /**
     * The failures logged at or after $since, newest first, at most $limit of them.
     *
     * @return array{log: string, failures: list<array{time: string, id: string, sender: ?string, recipient: string, error: string, status: string}>}
     */
    public function since(int $since, int $limit = self::DEFAULT_LIMIT): array
    {
        $state = $this->state();
        if ($state !== self::LOG_READABLE) {
            return ['log' => $state, 'failures' => []];
        }

        $kept = [];
        $senders = [];
        $files = $this->files($since);
        foreach ($files as $path) {
            foreach (self::lines($path) as $line) {
                $failure = self::read($line, $senders);
                if ($failure === null || strtotime($failure['time']) < $since) {
                    continue;
                }
                $kept[] = $failure;
                if (count($kept) > 2 * $limit) {
                    $kept = array_slice($kept, -$limit);
                }
            }
        }

        $failures = $this->withEarlierSenders(array_slice($kept, -$limit), $since, $files);

        return ['log' => self::LOG_READABLE, 'failures' => array_reverse($failures)];
    }

    /**
     * Fills in the senders of failures whose arrival is in a rotation last written before $since, newest first and
     * only as far back as a message lives: Debian's retry rules give one up after 4 days.
     *
     * @param  list<array{time: string, id: string, sender: ?string, recipient: string, error: string, status: string}>  $failures
     * @param  list<string>  $read  the files already read
     * @return list<array{time: string, id: string, sender: ?string, recipient: string, error: string, status: string}>
     */
    private function withEarlierSenders(array $failures, int $since, array $read): array
    {
        $missing = [];
        foreach ($failures as $failure) {
            if ($failure['sender'] === null) {
                $missing[$failure['id']] = true;
            }
        }
        if ($missing === []) {
            return $failures;
        }
        $earlier = array_reverse(array_values(array_diff($this->files($since - self::ARRIVAL_LOOKBACK_SECONDS), $read)));
        $found = [];
        foreach ($earlier as $path) {
            if (array_diff_key($missing, $found) === []) {
                break;
            }
            $senders = [];
            foreach (self::lines($path) as $line) {
                self::read($line, $senders);
            }
            $found += array_intersect_key($senders, $missing);
        }
        foreach ($failures as $i => $failure) {
            if ($failure['sender'] === null && isset($found[$failure['id']])) {
                $failures[$i]['sender'] = $found[$failure['id']];
            }
        }

        return $failures;
    }

    /** Whether the main log is there for core to read. */
    public function state(): string
    {
        $main = $this->dir.'/'.self::MAIN_LOG;
        if (! is_file($main)) {
            return is_dir($this->dir) && ! is_readable($this->dir) ? self::LOG_UNREADABLE : self::LOG_MISSING;
        }

        return is_readable($main) ? self::LOG_READABLE : self::LOG_UNREADABLE;
    }

    /**
     * The main log and its rotations (`mainlog.1`, `mainlog.2.gz`, ...) oldest first, without those last written
     * before $since, which hold nothing as recent.
     *
     * @return list<string>
     */
    public function files(int $since): array
    {
        $files = [];
        foreach (scandir($this->dir) ?: [] as $name) {
            if (preg_match('/^'.self::MAIN_LOG.'(?:\.(\d+))?(?:\.gz)?$/', $name, $match) !== 1) {
                continue;
            }
            $path = $this->dir.'/'.$name;
            $mtime = @filemtime($path);
            if ($mtime === false || $mtime < $since || ! is_readable($path)) {
                continue;
            }
            $files[$path] = (int) ($match[1] ?? 0);
        }
        arsort($files);

        return array_keys($files);
    }

    /**
     * The failure one log line records, or null for any other line. An arrival (`<=`) remembers the message's sender
     * in $senders until the message completes, so a failure names who sent it.
     *
     * @param  array<string, string>  $senders
     * @return array{time: string, id: string, sender: ?string, recipient: string, error: string, status: string}|null
     */
    public static function read(string $line, array &$senders): ?array
    {
        if (preg_match('/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)(?:\.\d+)?(?: ([+-]\d{4}))?(?: \[\d+\])? ('.self::ID.') (<=|\*\*|Completed)(.*)$/', rtrim($line, "\r\n"), $m) !== 1) {
            return null;
        }
        [, $time, $zone, $id, $flag, $rest] = $m;

        if ($flag === '<=') {
            $senders[$id] = self::address(preg_match('/^'.self::ADDRESS.'/', ltrim($rest), $from) === 1 ? $from[0] : (string) strtok(ltrim($rest), ' '));

            return null;
        }
        if ($flag === 'Completed') {
            unset($senders[$id]);

            return null;
        }

        return self::failure($time, $zone, $id, ltrim($rest), $senders[$id] ?? null);
    }

    /** @return array{time: string, id: string, sender: ?string, recipient: string, error: string, status: string}|null */
    private static function failure(string $time, string $zone, string $id, string $rest, ?string $sender): ?array
    {
        // `** <recipient> [<parent>] [P=<..>] [F=<sender>] [R=..] [T=..] [H=..]: <error>`; with no fields the colon
        // follows the recipient.
        [$recipient, $after] = self::recipient($rest);
        [$fields, $error] = array_pad(explode(': ', $after, 2), 2, '');
        $recipient = self::address($recipient);
        $error = trim($error);
        if ($recipient === '') {
            return null;
        }
        if (preg_match('/(?:^| )F=<([^>]*)>/', $fields, $from) === 1) {
            $sender ??= $from[1];
        }

        $stamp = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s O', $time.' '.($zone !== '' ? $zone : '+0000'));
        if ($stamp === false) {
            return null;
        }

        return [
            'time' => $stamp->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM),
            'id' => $id,
            'sender' => $sender,
            'recipient' => $recipient,
            'error' => $error,
            'status' => self::givenUp($error) ? self::STATUS_GIVEN_UP : self::STATUS_FAILED,
        ];
    }

    /**
     * The recipient of a `**` line and what follows it. Exim adds the original address in <> when it differs from the
     * one it delivered to: a redirect's parent, or a quoted local part, logged unquoted first (`a b@x <"a b"@x>`),
     * where it can hold spaces, ": " and "<". That one is returned as it was written.
     *
     * @return array{0: string, 1: string}
     */
    private static function recipient(string $rest): array
    {
        preg_match_all('/ <('.self::ADDRESS.')>(?=[ :]|$)/', $rest, $originals, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($originals as $original) {
            $unquoted = preg_replace_callback('/'.self::QUOTED.'/', static fn (array $q): string => (string) preg_replace('/\\\\(.)/s', '$1', substr($q[0], 1, -1)), $original[1][0]);
            if (str_contains($original[1][0], '"') && substr($rest, 0, $original[0][1]) === $unquoted) {
                return [$original[1][0], substr($rest, $original[0][1] + strlen($original[0][0]))];
            }
        }

        [$recipient, $after] = array_pad(explode(' ', $rest, 2), 2, '');

        return str_ends_with($recipient, ':') ? [substr($recipient, 0, -1), ': '.$after] : [$recipient, $after];
    }

    /** An address as Exim logs it, without angle brackets; `<>`, the null sender of a bounce, is ''. */
    private static function address(string $logged): string
    {
        return trim($logged, '<>');
    }

    private static function givenUp(string $error): bool
    {
        foreach (self::GIVEN_UP_REASONS as $reason) {
            if (stripos($error, $reason) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * The file's lines, a rotated `.gz` one through zlib, one at a time so a large log is never held whole.
     *
     * @return \Generator<int, string>
     */
    private static function lines(string $path): \Generator
    {
        $gz = str_ends_with($path, '.gz');
        $file = $gz ? @gzopen($path, 'rb') : @fopen($path, 'rb');
        if ($file === false) {
            return;
        }

        try {
            while (($line = $gz ? gzgets($file) : fgets($file)) !== false) {
                yield $line;
            }
        } finally {
            $gz ? gzclose($file) : fclose($file);
        }
    }
}
