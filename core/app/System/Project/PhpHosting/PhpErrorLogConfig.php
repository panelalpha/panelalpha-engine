<?php

namespace App\System\Project\PhpHosting;

use App\Lib\Domains\DomainPlan;
use App\Lib\Project\PhpErrorLog;
use App\Models\Domain;
use App\Models\User;
use App\System\Privileged;
use App\System\Project\PhpHosting;
use App\System\Project\Settings;
use App\System\Services\Exim;
use Illuminate\Support\Facades\Log;

/**
 * Makes every installed PHP version of an existing project log into its own `log/php`, as new projects' templates do,
 * in a directory the account's worker can write to, keeps a start-up warning out of it, and has PHP re-read a
 * document root's user INI within seconds. Its mail leaves with the site's own sender, and msmtp does not try a log
 * file the account cannot write.
 */
final class PhpErrorLogConfig
{
    private const INI_FILE = 'default.ini';

    private const POOL_FILE = 'fpm/pool.d/www.conf';

    /** Seconds PHP caches a document root's user INI; the project's ini carries it for lsphp. */
    public const USER_INI_CACHE_TTL = '3';

    /** The pool holds the same value for php-fpm, as an admin value that no project ini can raise. */
    public const POOL_USER_INI_CACHE_TTL_DIRECTIVE = 'php_admin_value[user_ini.cache_ttl]';

    public const POOL_USER_INI_CACHE_TTL_LINE = self::POOL_USER_INI_CACHE_TTL_DIRECTIVE.' = '.self::USER_INI_CACHE_TTL;

    /**
     * PHP keeps a document root's user INI for five minutes unless its ini says otherwise,
     * and a saved setting is meant to reach the site in seconds.
     *
     * @var array<string, string> directive => line appended when it is absent
     */
    private const INI_LINES = [
        'log_errors' => 'log_errors = On',
        'error_log' => 'error_log = /var/log/php/php_error.log',
        'user_ini.cache_ttl' => 'user_ini.cache_ttl = '.self::USER_INI_CACHE_TTL,
        'sendmail_path' => self::SENDMAIL_PATH_LINE,
    ];

    /**
     * msmtp takes the envelope sender from the message's From header (wp_mail()'s wordpress@<site>), not msmtprc's
     * fallback: bounces then go to the site, and the relay passes a sender on the project's own domains and refuses any
     * other (templates/config/exim/panelalpha/acl-data).
     *
     * msmtp's --read-envelope-from sends nothing when the headers carry no From ("envelope-from address is missing"),
     * and refuses the -f that mail()'s fifth argument and PHPMailer's Sender pass. So it is asked for only when the
     * headers have a From and no -f is given; otherwise msmtp sends as the -f address or as msmtprc's `from`, as it did
     * before. The message is kept in a file because msmtp has to read it again from the start. No `${`, which PHP's
     * ini reader would expand, and no double quote, which would end the value.
     */
    public const SENDMAIL_PATH_LINE = <<<'INI'
        sendmail_path = "/bin/sh -c 't=$(mktemp) || exit 75; cat >$t; e=; sed /^[[:space:]]*$/q $t | grep -qi ^from: && e=--read-envelope-from; for a; do case $a in -f*|--from*) e=;; esac; done; /usr/sbin/sendmail -t -i $e $@ <$t; r=$?; rm -f $t; exit $r' sendmail"
        INI;

    /**
     * Values the engine itself wrote before, replaced by its current line; any other value is the project's own.
     *
     * @var array<string, list<string>> directive => earlier engine values
     */
    private const SUPERSEDED_VALUES = [
        'sendmail_path' => ['"/usr/sbin/sendmail -t -i --read-envelope-from"'],
    ];

    /** The sender of mail that names none, at the project's main domain; the relay rewrites one it does not serve. */
    public const DEFAULT_SENDER_LOCAL_PART = 'no-reply';

    /** The account's msmtp config, mounted read-only at /etc/msmtprc. */
    private const MSMTPRC = 'msmtp/msmtprc';

    /**
     * From 8.4 PHP reserves a JIT buffer by default, and with the ionCube loader
     * installed it then warns at every start that the JIT is disabled.
     *
     * @var array<string, string>
     */
    private const JIT_LINES = [
        'opcache.jit_buffer_size' => 'opcache.jit_buffer_size = 0',
    ];

    private const JIT_BUFFER_DEFAULT_SINCE = '8.4';

    /** @var list<string> directives the engine holds at its own value, whatever the file says */
    private const ENFORCED_LINES = ['user_ini.cache_ttl'];

    /** @var array<string, string> */
    private const POOL_LINES = [
        'catch_workers_output' => 'catch_workers_output = yes',
        'decorate_workers_output' => 'decorate_workers_output = no',
        self::POOL_USER_INI_CACHE_TTL_DIRECTIVE => self::POOL_USER_INI_CACHE_TTL_LINE,
    ];

    /** @var list<string> */
    private const ENFORCED_POOL_LINES = [self::POOL_USER_INI_CACHE_TTL_DIRECTIVE];

    /** Beside the pool, in the directory php-fpm.conf includes. */
    public const FPM_GLOBAL_FILE = 'fpm/pool.d/panelalpha-global.conf';

    /**
     * The image's php-fpm.conf waits 0 s on a reload, so its workers were killed mid-request (503) like on a restart.
     * php-fpm reads a [global] section in any file it includes; the master waits this long for busy workers to finish.
     */
    public const FPM_GLOBAL = "[global]\nprocess_control_timeout = 30s\n";

    /**
     * A handler reads its ini, and php-fpm its pool, only when it starts: the versions whose files this changed are
     * returned, for a caller whose handlers are already running to restart them.
     *
     * @return array{ini: list<string>, pool: list<string>} PHP versions whose default.ini / FPM pool was rewritten
     */
    public function apply(PhpHosting $project): array
    {
        $system = $project->system();
        $projectDir = $system->projectDirPath($project->username());

        $changed = ['ini' => [], 'pool' => []];
        foreach ($system->php()->listAvailablePhpVersions() as $version) {
            if ($this->appendMissingLines(
                "{$projectDir}/php/{$version}/".self::INI_FILE,
                $this->iniLines($version),
                self::ENFORCED_LINES
            )) {
                $changed['ini'][] = $version;
            }
            $poolChanged = $this->appendMissingLines(
                "{$projectDir}/php/{$version}/".self::POOL_FILE,
                self::POOL_LINES,
                self::ENFORCED_POOL_LINES
            );
            if ($this->writeFpmGlobal("{$projectDir}/php/{$version}") || $poolChanged) {
                $changed['pool'][] = $version;
            }
        }

        $this->ensureLogDir($project, "{$projectDir}/log/php");
        $this->ensureLogFile($project, "{$projectDir}/log/php");
        $this->setMsmtpDefaultSender($project, "{$projectDir}/".self::MSMTPRC);
        $this->dropMsmtpLogFile("{$projectDir}/".self::MSMTPRC);

        return $changed;
    }

    /** Only where the version has a pool: a version the template did not ship has no php-fpm to read it. */
    private function writeFpmGlobal(string $versionDir): bool
    {
        if (! is_file($versionDir.'/'.self::POOL_FILE)) {
            return false;
        }
        $path = $versionDir.'/'.self::FPM_GLOBAL_FILE;
        if (@file_get_contents($path) === self::FPM_GLOBAL) {
            return false;
        }

        return file_put_contents($path, self::FPM_GLOBAL) !== false;
    }

    /**
     * msmtp ran as the account and could not open /var/log/msmtp.log (the project's engine-owned `log`), so every
     * mail() printed "cannot log to /var/log/msmtp.log: Permission denied". The relay logs each message already.
     * Rewritten in place: the container's bind mount follows the file, not its name.
     */
    private function dropMsmtpLogFile(string $path): void
    {
        if (! is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        $without = (string) preg_replace('/^[ \t]*logfile\b.*(?:\n|$)/m', '', $contents);
        if ($without !== $contents) {
            file_put_contents($path, $without);
        }
    }

    /**
     * The default sender again, after the project's domains changed: a rename, a main domain switch, or a domain added
     * or removed. Best-effort: the change itself is done, so a failure is only logged.
     */
    public static function followDomains(User $user): void
    {
        try {
            $project = $user->project();
            $runtime = $project->runtime();
            if ($runtime instanceof PhpHosting) {
                (new self)->setMsmtpDefaultSender($runtime, $project->projectDirPath().'/'.self::MSMTPRC);
            }
        } catch (\Throwable $e) {
            Log::warning("Could not update the default mail sender of {$user->username}: ".$e->getMessage());
        }
    }

    /**
     * Mail that names no sender leaves as msmtprc's `from`, which the templates ship as no-reply@localhost, a sender the
     * relay refuses. The project's main domain says whose mail it is. Only an address the engine wrote is replaced.
     * Rewritten in place, as above.
     */
    private function setMsmtpDefaultSender(PhpHosting $project, string $path): void
    {
        $domain = self::senderDomain($project);
        if ($domain === null || ! is_file($path)) {
            return;
        }

        $contents = (string) file_get_contents($path);
        $pattern = '/^([ \t]*from[ \t]+)'.preg_quote(self::DEFAULT_SENDER_LOCAL_PART, '/').'@[^\s]*$/m';
        $sender = self::DEFAULT_SENDER_LOCAL_PART.'@'.$domain;
        $updated = (string) preg_replace_callback($pattern, static fn (array $m): string => $m[1].$sender, $contents, 1);
        if ($updated !== $contents) {
            file_put_contents($path, $updated);
        }
    }

    /**
     * The main domain, unless it is a name under PanelAlpha's shared zones, which the relay refuses as a sender
     * ({@see Exim::senderAcl()}): then the first of the project's other domains, aliases and extra sender domains the
     * relay takes. A project with none keeps its main domain. An account not saved yet has no domains to read.
     */
    private static function senderDomain(PhpHosting $project): ?string
    {
        $user = $project->userModel();
        if (! $user->exists) {
            return null;
        }
        $main = $user->getMainDomain();
        $names = [(string) $main?->domain, ...($main?->getAliases() ?? [])];
        foreach ($user->domains()->getQuery()->orderBy('id')->get() as $domain) {
            /** @var Domain $domain */
            $names = [...$names, (string) $domain->domain, ...$domain->getAliases()];
        }
        $names = [...$names, ...Settings::mailSenderDomainsExtraOf($user)];

        $first = null;
        foreach ($names as $name) {
            $name = strtolower(trim((string) $name));
            if (preg_match('/\A[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?\z/', $name) !== 1) {
                continue;
            }
            $first ??= $name;
            if (! DomainPlan::isSharedZone($name)) {
                return $name;
            }
        }

        return $first;
    }

    /**
     * @return array<string, string>
     */
    private function iniLines(string $version): array
    {
        if (version_compare($version, self::JIT_BUFFER_DEFAULT_SINCE, '<')) {
            return self::INI_LINES;
        }

        return self::INI_LINES + self::JIT_LINES;
    }

    /**
     * A directive already in the file is left alone, so a project that carries its own value keeps it,
     * except the ones the engine holds and a value it wrote earlier itself: those are rewritten, never duplicated.
     *
     * @param  array<string, string>  $lines
     * @param  list<string>  $enforced
     * @return bool whether the file was rewritten
     */
    private function appendMissingLines(string $path, array $lines, array $enforced = []): bool
    {
        if (! is_file($path)) {
            return false;
        }

        $contents = (string) file_get_contents($path);
        $changed = false;
        foreach ($lines as $directive => $line) {
            $pattern = '/^\s*'.preg_quote($directive, '/').'\s*=(.*)$/mi';
            if (preg_match($pattern, $contents, $found) === 1) {
                $current = trim($found[1]);
                $engines = in_array($directive, $enforced, true) || in_array($current, self::SUPERSEDED_VALUES[$directive] ?? [], true);
                if (! $engines || $current === self::lineValue($line)) {
                    continue;
                }
                $contents = (string) preg_replace_callback($pattern, static fn (): string => $line, $contents, 1);
                $changed = true;

                continue;
            }
            $contents = rtrim($contents, "\n")."\n{$line}\n";
            $changed = true;
        }

        if ($changed) {
            file_put_contents($path, $contents);
        }

        return $changed;
    }

    private static function lineValue(string $line): string
    {
        return trim(explode('=', $line, 2)[1]);
    }

    /**
     * The project directory is www-data's but FPM workers run as the account, so the log directory is handed to it.
     * Root names only `log/php`, an engine-owned `log` entry the account cannot rename or replace, never what it holds.
     */
    private function ensureLogDir(PhpHosting $project, string $dir): void
    {
        $system = $project->system();
        $system->exec(Privileged::files()->makeDirectories($dir));
        $owner = $project->userModel()->getChownString();
        if ($owner !== null) {
            $system->exec(Privileged::files()->changeOwner($owner, $dir));
        }
        $system->exec(Privileged::files()->changeMode('755', $dir));
    }

    /**
     * FPM's master creates it as root, which the worker cannot append to and the API must refuse to read. It all runs
     * as the account in a directory it can rewrite at any time, so a link it swaps in reaches only what it could itself.
     */
    private function ensureLogFile(PhpHosting $project, string $dir): void
    {
        $owner = $project->userModel()->getChownString();
        if ($owner === null) {
            return;
        }

        $file = $dir.'/'.PhpErrorLog::FILE_NAME;
        [$uid, $gid] = $project->project()->fileManager()->accountIds();
        $project->system()->exec(Privileged::account()->ensureLogFile($uid, $gid, $file, $owner));
    }
}
