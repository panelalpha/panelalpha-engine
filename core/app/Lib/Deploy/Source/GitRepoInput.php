<?php

namespace App\Lib\Deploy\Source;

/**
 * Whether this engine can clone a repository URL: the one answer for POST /projects and POST /source/inspect, Laravel-free
 * for SourceResolver. A rejection suggests, never substitutes: a silent rewrite of `git@…` fails a stage later, untraceably.
 */
final class GitRepoInput
{
    public const MAX_LENGTH = 2048;

    public const EMBEDDED_CREDENTIALS = 'A repository URL must not embed credentials. Send the token separately instead: '
        .'the engine injects it at clone time and never writes it to .git/config.';

    /** The clone protocols this engine speaks over a URL. SSH only with a project's deploy key ({@see sshProblem()}). */
    public const SCHEMES = ['http', 'https'];

    private const SCP_STYLE = '#^[^@\s/]+@(\[[^\]]+\]|[^:\s/]+):[^\s]+$#';

    /** C0 controls and DEL: no clone URL carries one raw, and a NUL fails every shell-out at clone time. */
    private const CONTROL_CHARACTERS = '/[\x00-\x1F\x7F]/';

    public const CONTROL_CHARACTERS_MESSAGE = 'A repository URL must not contain control characters such as a NUL '
        .'byte, a tab or a line break.';

    /**
     * Hosts where a repository is always `owner/repo`. A list rather than a
     * rule, because a self-hosted server serves `https://host/repo.git`.
     *
     * @var list<string>
     */
    private const FORGE_HOSTS = [
        'github.com', 'gitlab.com', 'bitbucket.org', 'codeberg.org', 'gitea.com', 'sr.ht',
    ];

    /** Forges where `git@host:owner/repo.git` is `https://host/owner/repo.git`. */
    private const HTTPS_FORGES = ['github.com', 'gitlab.com', 'bitbucket.org', 'codeberg.org', 'gitea.com'];

    /**
     * The forge a bare `owner/repo` means when nothing says otherwise, as
     * `system:example:create` assumes too.
     */
    public const DEFAULT_SHORTHAND_HOST = 'github.com';

    /**
     * A bare two-segment `owner/repo` spelled out as the URL it means; anything with a scheme, a host or an SSH shape is left
     * alone. `$host` is the forge to assume (`default_git_host`); null or empty means {@see DEFAULT_SHORTHAND_HOST}.
     */
    public static function expandShorthand(string $raw, ?string $host = null): string
    {
        $value = trim($raw);
        if ($value === '' || self::isSsh($value) || preg_match('#^[a-z][a-z0-9+.-]*://#i', $value) === 1) {
            return $value;
        }

        return self::isShorthand($value)
            ? 'https://'.self::shorthandHost($host).'/'.$value
            : $value;
    }

    /**
     * A bare `owner/repo`. A host carries a dot and an owner does not, so `gitea.com/repo` is a URL with its scheme left
     * off (normalise()'s job), and only a dotless first segment is the shorthand.
     */
    public static function isShorthand(string $raw): bool
    {
        $value = trim($raw);

        return ! self::isSsh($value) && preg_match('#^[^/\s.:@]+/[^/\s]+$#', $value) === 1;
    }

    /**
     * A configured host as it was typed: `https://gitlab.com/` and
     * `gitlab.com` are the same answer, and an empty one is no answer.
     */
    private static function shorthandHost(?string $host): string
    {
        $host = trim($host ?? '');
        $host = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', $host);
        $host = trim($host, '/');

        return $host === '' ? self::DEFAULT_SHORTHAND_HOST : $host;
    }

    /**
     * Supply the scheme a caller left off `github.com/owner/repo`. A bare `owner/repo` is left alone: `https://owner/repo`
     * would send the probe to a host called `owner`, and problem() suggests the URL instead.
     */
    public static function normalise(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || self::isSsh($raw) || self::isShorthand($raw)
            || preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw) === 1) {
            return $raw;
        }

        return 'https://'.ltrim($raw, '/');
    }

    /** A NUL, line break or other control character anywhere in the value; trim() only strips them at the ends. */
    public static function hasControlCharacters(string $raw): bool
    {
        return preg_match(self::CONTROL_CHARACTERS, $raw) === 1;
    }

    /** An HTTP(S) URL with a user or password in it; an SSH remote's user is its login, not a credential. */
    public static function embedsCredentials(string $raw): bool
    {
        if (self::isSsh($raw)) {
            return false;
        }
        $parts = parse_url(self::normalise($raw));

        return is_array($parts) && (isset($parts['user']) || isset($parts['pass']));
    }

    public static function isSsh(string $raw): bool
    {
        $raw = trim($raw);

        return stripos($raw, 'ssh://') === 0 || preg_match(self::SCP_STYLE, $raw) === 1;
    }

    /**
     * The host of an SSH remote as known_hosts names it -- `[host]:port` off
     * port 22 -- or null when the URL is not an SSH remote with a host.
     */
    public static function sshHost(string $raw): ?string
    {
        $raw = trim($raw);
        if (! self::isSsh($raw)) {
            return null;
        }
        if (stripos($raw, 'ssh://') === 0) {
            $host = strtolower((string) parse_url($raw, PHP_URL_HOST));
            $port = (int) (parse_url($raw, PHP_URL_PORT) ?: 22);
        } else {
            preg_match(self::SCP_STYLE, $raw, $m);
            $host = strtolower(trim($m[1], '[]'));
            $port = 22;
        }
        if ($host === '') {
            return null;
        }

        return $port === 22 ? $host : "[{$host}]:{$port}";
    }

    /**
     * An SSH remote for a project that holds a deploy key: refused only when
     * its host key is not pinned, since the clone would then fail on it.
     *
     * @param  callable(string): bool  $pinned
     * @return ?array<string, mixed>
     */
    public static function sshProblemWithKey(string $field, string $raw, callable $pinned): ?array
    {
        if (self::hasControlCharacters(trim($raw))) {
            return self::problemOf($field, 'malformed', self::CONTROL_CHARACTERS_MESSAGE);
        }
        $host = self::sshHost($raw);
        if ($host === null) {
            return self::namesNoHost($field, $raw);
        }
        if ($pinned($host)) {
            return null;
        }

        return [
            'field' => $field,
            'code' => $field.'_ssh_host_not_pinned',
            'message' => "The host key of {$host} is not pinned, so the clone could not verify the server. "
                .'Pin it on the project\'s deploy key.',
            'host' => $host,
            'expected' => 'an SSH remote on github.com, gitlab.com, bitbucket.org or a host pinned on the deploy key',
            'examples' => ['git@github.com:owner/repo.git', 'ssh://git@git.example.com:2222/owner/repo.git'],
        ];
    }

    /** An SSH remote that names no host, which no key can reach; null when it names one. */
    private static function sshHostProblem(string $field, string $raw): ?array
    {
        return self::sshHost($raw) === null ? self::namesNoHost($field, $raw) : null;
    }

    /** @return array<string, mixed> */
    private static function namesNoHost(string $field, string $raw): array
    {
        return self::problemOf($field, 'malformed', "'{$raw}' names no host.");
    }

    /**
     * The HTTPS spelling of an SSH remote on a forge that serves the same path over HTTPS, or null. Any other host, or a
     * forge on another SSH port, is not guessed: its HTTPS address and port are its own.
     */
    public static function httpsEquivalent(string $raw): ?string
    {
        if (! in_array(self::sshHost($raw), self::HTTPS_FORGES, true)) {
            return null;
        }
        $parsed = RepoUrl::parse(trim($raw));

        return $parsed === null
            ? null
            : 'https://'.$parsed['host'].'/'.$parsed['owner'].'/'.$parsed['repo'].'.git';
    }

    /**
     * Shorthand is suggested, not expanded: the CLI assumes GitHub for its operator, but an API caller may mean any forge.
     *
     * @param  bool  $forToken  a `git_token` came with it, so HTTP is out too
     * @param  bool  $sshWithKey  a deploy key came with it, so an SSH remote is cloned with that key
     * @return ?array<string, mixed>
     */
    public static function problem(string $field, string $raw, bool $forToken = false, bool $sshWithKey = false): ?array
    {
        $value = trim($raw);
        if ($value === '') {
            return null;
        }
        // Before parse_url(), which reads each control character as `_` and so would pass `octo\0cat` as `octo_cat`.
        if (self::hasControlCharacters($value)) {
            return self::problemOf($field, 'malformed', self::CONTROL_CHARACTERS_MESSAGE);
        }
        if (strlen($value) > self::MAX_LENGTH) {
            return self::problemOf($field, 'too_long',
                'A repository URL must be at most '.self::MAX_LENGTH.' characters.');
        }
        if (self::isSsh($value)) {
            return $sshWithKey ? self::sshHostProblem($field, $value) : self::sshProblem($field, $value);
        }
        if (self::isShorthand($value)) {
            $url = self::expandShorthand($value);

            return self::problemOf($field, 'shorthand',
                "'{$value}' is owner/repo shorthand, not a repository URL, and the host is not guessed. "
                ."If it is on GitHub, send {$url}.",
                $url);
        }

        return self::urlProblem($field, $value, $forToken);
    }

    /**
     * Credentials in the URL, which `git_token` exists to replace, would reach process arguments and .git/config.
     *
     * @return ?array<string, mixed>
     */
    private static function urlProblem(string $field, string $value, bool $forToken): ?array
    {
        $url = self::normalise($value);
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return self::problemOf($field, 'malformed',
                "'{$value}' could not be read as a repository URL.");
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, self::SCHEMES, true)) {
            return self::problemOf($field, 'unsupported_scheme',
                "The engine clones over HTTPS; '{$scheme}' is not a scheme it can use.");
        }
        if (empty($parts['host'])) {
            return self::problemOf($field, 'no_host', "'{$value}' names no host.");
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return self::problemOf($field, 'embedded_credentials', self::EMBEDDED_CREDENTIALS, GitUrl::sanitize($url));
        }

        return self::pathProblem($field, $value, $parts) ?? self::tokenProblem($field, $url, $scheme, $forToken);
    }

    /**
     * @param  array<string, mixed>  $parts
     * @return ?array<string, mixed>
     */
    private static function pathProblem(string $field, string $value, array $parts): ?array
    {
        $segments = self::pathSegments($parts['path'] ?? '');
        if ($segments === []) {
            return self::problemOf($field, 'incomplete', "'{$value}' names a host but no repository.");
        }
        if (count($segments) < 2 && in_array(strtolower($parts['host']), self::FORGE_HOSTS, true)) {
            return self::problemOf($field, 'incomplete',
                "'{$value}' names an account on {$parts['host']}, not a repository. "
                .'Add the repository name.');
        }

        return null;
    }

    /**
     * Asked last, so a caller with a token and a typo hears about the typo.
     *
     * @return ?array<string, mixed>
     */
    private static function tokenProblem(string $field, string $url, string $scheme, bool $forToken): ?array
    {
        if ($forToken && $scheme !== 'https') {
            return self::problemOf($field, 'token_requires_https',
                'A Git token requires an HTTPS repository URL.',
                'https://'.substr($url, strlen($scheme) + 3));
        }

        return null;
    }

    /**
     * Refused rather than attempted: an SSH remote clones only with a
     * project's deploy key, and there is no project yet to hold one.
     *
     * @return array<string, mixed>
     */
    public static function sshProblem(string $field, string $value): array
    {
        $message = 'An SSH remote clones only with a project\'s deploy key, and a project has none until it '
            .'exists. Create the project without a repository, create its deploy key, add the public key to the '
            .'repository as a deploy key, then connect the SSH remote.';
        $https = self::httpsEquivalent($value);

        return self::problemOf(
            $field,
            'ssh_unsupported',
            $https === null ? $message : $message.' Or use '.$https.', with a token if it is private.',
            $https
        );
    }

    /** @return list<string> */
    private static function pathSegments(string $path): array
    {
        return array_values(array_filter(
            explode('/', trim($path, '/')),
            static fn (string $s): bool => $s !== ''
        ));
    }

    /** @return array<string, mixed> */
    private static function problemOf(
        string $field,
        string $code,
        string $message,
        ?string $suggestion = null
    ): array {
        return array_filter([
            'field' => $field,
            'code' => $field.'_'.$code,
            'message' => $message,
            'expected' => 'https://<host>/<owner>/<repo>[.git]',
            'suggestion' => $suggestion,
            'examples' => ['https://github.com/owner/repo.git', 'github.com/owner/repo'],
        ], static fn (mixed $v): bool => $v !== null);
    }
}
