<?php

namespace App\Lib\Deploy\Compose;

use App\Lib\Deploy\Detect\DockerfileFinder;
use App\Lib\Deploy\Port\EnvVarDefault;

/**
 * Checkout paths a service bind-mounts read-write, and the user it runs as.
 *
 * The checkout belongs to the account's uid; an image that drops to its own
 * user (stringer's uid 1000) cannot write a file it is handed, though it works
 * on a workstation where the developer happens to be uid 1000 too.
 */
final class WritableProjectBinds
{
    /**
     * Options of shadow's `useradd`, Debian's `adduser` and BusyBox's `adduser` that take the next word as
     * their value, so a group or home named like the user is not read as the user.
     *
     * @var list<string>
     */
    private const USERADD_OPTIONS_WITH_VALUE = [
        '-g', '--gid', '-G', '--groups', '--ingroup', '--add-extra-groups', '-d', '-h', '--home', '--home-dir',
        '-s', '--shell', '-c', '--comment', '--gecos', '-k', '--skel', '-K', '--key', '-e', '--expiredate',
        '-f', '--inactive', '-p', '--password', '-R', '--root', '-P', '--prefix', '-b', '--base-dir',
        '-Z', '--selinux-user', '--conf', '--firstuid', '--lastuid',
    ];

    /**
     * @param  array<string, mixed>  $compose  the run file, whose relative paths are relative to $projectDir
     * @return array<string, array{image: ?string, user: ?string, sources: list<string>}> service => what it writes
     */
    public static function of(array $compose, string $projectDir): array
    {
        $projectDir = rtrim($projectDir, '/');
        $services = $compose['services'] ?? null;
        if (! is_array($services) || $projectDir === '') {
            return [];
        }

        $out = [];
        foreach ($services as $name => $service) {
            if (! is_array($service) || ! is_array($service['volumes'] ?? null)) {
                continue;
            }
            $sources = [];
            foreach ($service['volumes'] as $volume) {
                $source = self::writableSource($volume, $projectDir);
                if ($source !== null) {
                    $sources[$source] = true;
                }
            }
            if ($sources === []) {
                continue;
            }
            $image = is_string($service['image'] ?? null) && trim($service['image']) !== '' ? trim($service['image']) : null;
            $user = is_scalar($service['user'] ?? null) ? trim(EnvVarDefault::resolve((string) $service['user'])) : '';
            $user = $user === '' || str_contains($user, '$') ? null : $user;
            $out[(string) $name] = ['image' => $image, 'user' => $user, 'sources' => array_keys($sources)];
        }

        return $out;
    }

    /**
     * The uid a `user` spec runs as: `1000`, `1000:1000`, or a name looked up
     * in the image's passwd. Null for root or anything unresolvable.
     */
    public static function uidOf(string $user, ?string $passwd = null): ?int
    {
        $name = trim(explode(':', trim($user), 2)[0]);
        if ($name === '' || $name === 'root' || $name === '0') {
            return null;
        }
        if (ctype_digit($name)) {
            return (int) $name;
        }
        foreach (preg_split('/\R/', (string) $passwd) ?: [] as $line) {
            $fields = explode(':', $line);
            if (count($fields) >= 3 && $fields[0] === $name && ctype_digit($fields[2])) {
                return (int) $fields[2] === 0 ? null : (int) $fields[2];
            }
        }

        return null;
    }

    /**
     * The uid a Dockerfile gives the user it names with a literal uid (`useradd --uid 10001 ... telegramail`,
     * `adduser -S -u 1001 nextjs`), for a `USER telegramail` read before the image exists to read its passwd.
     * Null for a uid behind a variable, root, or a user the file does not create.
     */
    public static function dockerfileUid(string $contents, string $user): ?int
    {
        $name = trim(explode(':', trim($user), 2)[0]);
        if ($name === '' || ctype_digit($name) || str_contains($name, '$')) {
            return null;
        }
        $joined = (string) preg_replace('/\\\\[ \t]*\r?\n/', ' ', DockerfileFinder::withoutHeredocBodies($contents));
        $uid = null;
        foreach (preg_split('/\R|&&|\|\||;/', $joined) ?: [] as $command) {
            if (preg_match('/(?:^|\s)(?:useradd|adduser)\s+(.+)$/', $command, $m) === 1) {
                $uid = self::createdUid(preg_split('/\s+/', trim($m[1])) ?: [], $name) ?? $uid;
            }
        }

        return $uid === 0 ? null : $uid;
    }

    /**
     * The literal uid one `useradd`/`adduser` gives $name, which must stand as an operand of its own, not as
     * the value of an option (`-g app ... app`).
     *
     * @param  list<string>  $tokens
     */
    private static function createdUid(array $tokens, string $name): ?int
    {
        $uid = null;
        $named = false;
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            $token = trim($tokens[$i], '"\'');
            if (preg_match('/^(?:-u|--uid)(?:=?(\S+))?$/', $token, $m) === 1) {
                $value = ($m[1] ?? '') !== '' ? $m[1] : trim($tokens[++$i] ?? '', '"\'');
                $uid = ctype_digit($value) ? (int) $value : null;
            } elseif (in_array($token, self::USERADD_OPTIONS_WITH_VALUE, true)) {
                $i++;
            } elseif ($token === $name) {
                $named = true;
            }
        }

        return $named ? $uid : null;
    }

    /**
     * Who an image built from $contents runs as, read before it is built: the
     * last literal `USER` of the final stage (following `FROM <stage>`), or,
     * when no stage sets one, the registry image the chain starts from, whose
     * own user it inherits. Both null when a `$` or a loop leaves it unknown.
     *
     * @return array{user: ?string, base: ?string}
     */
    public static function dockerfileUser(string $contents): array
    {
        $stages = [];
        $current = null;
        foreach (preg_split('/\R/', DockerfileFinder::withoutHeredocBodies($contents)) ?: [] as $line) {
            if (preg_match(DockerfileFinder::FROM_LINE_PATTERN, $line, $m) === 1) {
                $stages[] = ['from' => $m[1], 'alias' => strtolower($m[2] ?? ''), 'user' => null];
                $current = count($stages) - 1;
            } elseif ($current !== null && preg_match('/^\s*USER\s+(\S+)\s*$/i', $line, $m) === 1) {
                $stages[$current]['user'] = $m[1];
            }
        }

        for ($i = count($stages) - 1, $hops = 0; $i >= 0 && $hops <= count($stages); $hops++) {
            $stage = $stages[$i];
            if ($stage['user'] !== null) {
                return ['user' => str_contains($stage['user'], '$') ? null : $stage['user'], 'base' => null];
            }
            $parent = null;
            foreach (array_slice($stages, 0, $i) as $j => $earlier) {
                if ($earlier['alias'] !== '' && $earlier['alias'] === strtolower($stage['from'])) {
                    $parent = $j;
                }
            }
            if ($parent === null) {
                return ['user' => null, 'base' => str_contains($stage['from'], '$') ? null : $stage['from']];
            }
            $i = $parent;
        }

        return ['user' => null, 'base' => null];
    }

    /**
     * An absolute path strictly inside the checkout, for a read-write bind.
     * The checkout root itself is never handed over: it holds .git and the
     * engine's own files.
     *
     * @param  mixed  $volume
     */
    private static function writableSource($volume, string $projectDir): ?string
    {
        if (is_string($volume)) {
            $parts = explode(':', EnvVarDefault::resolve($volume));
            if (count($parts) < 2) {
                return null;
            }
            $mode = count($parts) >= 3 ? $parts[count($parts) - 1] : '';
            if (in_array('ro', explode(',', $mode), true)) {
                return null;
            }
            $source = $parts[0];
        } elseif (is_array($volume)) {
            if (strtolower((string) ($volume['type'] ?? '')) !== 'bind' || ! empty($volume['read_only'])) {
                return null;
            }
            $source = EnvVarDefault::resolve((string) ($volume['source'] ?? ''));
        } else {
            return null;
        }

        $source = trim($source);
        if ($source === '' || str_contains($source, '$')) {
            return null;
        }
        if (str_starts_with($source, './') || str_starts_with($source, '../') || $source === '.') {
            $source = $projectDir.'/'.$source;
        } elseif (! str_starts_with($source, '/')) {
            return null;
        }
        $source = self::normalised($source);
        if ($source === null || ! str_starts_with($source, $projectDir.'/')) {
            return null;
        }

        return $source;
    }

    /** $path with `.` and `..` resolved without touching the disk; null when `..` climbs past the root. */
    public static function normalised(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);

                continue;
            }
            $parts[] = $part;
        }

        return '/'.implode('/', $parts);
    }
}
