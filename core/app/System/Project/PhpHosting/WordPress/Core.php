<?php

namespace App\System\Project\PhpHosting\WordPress;

use Closure;
use Illuminate\Support\Facades\Log;

/**
 * Named core operations for a PHP hosting WordPress install. Any is-installed exit other than 0 or 1 is a failure,
 * never "not installed", so a caller does not install over a broken but existing site.
 */
final class Core
{
    public const VERSION_FILE = 'wp-includes/version.php';

    private const DEFAULT_LOCALE = 'en_US';

    /** The structure WordPress itself sets while it installs, when its check that pretty links work passes. */
    public const PRETTY_PERMALINKS = '/%year%/%monthnum%/%day%/%postname%/';

    public const STATE_INSTALLED = 'installed';

    public const STATE_NOT_INSTALLED = 'not_installed';

    public const STATE_NO_CONFIG = 'no_config';

    public const STATE_DB_UNREACHABLE = 'db_unreachable';

    public const STATE_NO_CORE = 'no_core';

    public const STATE_NO_DB_CLIENT = 'no_db_client';

    public const STATE_UNKNOWN = 'unknown';

    /** WP-CLI's error when the path holds no wp-includes/version.php. */
    public const NO_CORE_MESSAGE = 'This does not seem to be a WordPress installation.';

    /** WP-CLI's error when core is there but no wp-config.php is found for it. */
    public const NO_CONFIG_MESSAGE = "'wp-config.php' not found.";

    /** Checked in this order; the first message found in the output decides the state. */
    private const NOT_INSTALLED_REASONS = [
        self::NO_CORE_MESSAGE => self::STATE_NO_CORE,
        self::NO_CONFIG_MESSAGE => self::STATE_NO_CONFIG,
    ];

    /** Loads wp-config.php only and runs the MySQL client against the database it names. */
    public const DB_PROBE = ['db', 'query', 'SELECT 1'];

    /** The shell's exit code when the probe's mysql client is not installed. */
    private const COMMAND_NOT_FOUND_EXIT = 127;

    /** A MySQL or MariaDB client error code, from `mysql` (ERROR 2005) or `mysqlcheck` (Got error: 2005). */
    public const MYSQL_CLIENT_ERROR_PATTERN = '/\b(?:ERROR|Got error:) \d{4}\b/';

    /** PHP diagnostics WordPress may print under CLI without anything being wrong, with or without the error log's timestamp. */
    public const PHP_DIAGNOSTIC_PATTERN = '/^(?:\[[^\]]*\]\s*)?(?:PHP )?(?:Warning|Notice|Deprecated|Strict Standards):/';

    /** WP-CLI's error when wordpress.org serves no release at the requested version. */
    private const RELEASE_NOT_FOUND_MESSAGE = 'Release not found';

    /**
     * A version wordpress.org can publish, in WordPress's own format: a release number, which may name a beta or a
     * release candidate (6.8-beta2, 6.8-RC1) or an alpha build (6.9-alpha-60123).
     */
    private const RELEASE_VERSION_PATTERN = '/^\d+\.\d+(\.\d+)?(-(alpha|beta\d+|RC\d+)(-[0-9A-Za-z]+)*)?$/D';

    /** WP-CLI's own names for something other than a release: the newest one, and its nightly build. */
    private const SPECIAL_VERSIONS = ['latest', 'nightly', 'trunk'];

    /** How many times `wp core download` is run before a network failure is the answer. */
    public const DOWNLOAD_ATTEMPTS = 3;

    /** Seconds waited before the second and the third attempt. */
    private const DOWNLOAD_RETRY_DELAYS = [5, 15];

    /**
     * What another attempt can get past: cURL failing to resolve, connect, finish the TLS handshake or get a whole reply
     * in time (6, 7, 28, 35, 52, 56), or wordpress.org answering 5xx.
     */
    private const TRANSIENT_DOWNLOAD_PATTERN = '/cURL error (?:6|7|28|35|52|56)\b|HTTP code 5\d\d\b/';

    /**
     * @param  ?Closure(string): void  $installed  told the directory WordPress was installed into
     * @param  ?Closure(int): void  $pause  waits the given seconds between download attempts
     */
    public function __construct(
        private WpCli $cli,
        private ?Closure $installed = null,
        private ?Closure $pause = null,
    ) {}

    /**
     * The state says why core is not installed, from WP-CLI's untranslated messages and a `wp db query` probe (WordPress's
     * own connection error is in the site's language); what the engine cannot tell is "unknown", never a guess.
     *
     * @return array{installed: bool, version: string|null, state: string}
     */
    public function status(): array
    {
        $state = $this->installState();
        $installed = $state === self::STATE_INSTALLED;

        return [
            'installed' => $installed,
            'version' => $state === self::STATE_NO_CORE ? null : $this->version($installed),
            'state' => $state,
        ];
    }

    private function installState(): string
    {
        try {
            $result = $this->cli->run(['core', 'is-installed']);
        } catch (WordPressNotFound) {
            return self::STATE_NO_CORE;
        }

        return match ($result['exit_code'] ?? 1) {
            0 => self::STATE_INSTALLED,
            1 => $this->notInstalledState($result),
            default => throw new Exception($this->cli->failureMessage($result)),
        };
    }

    /**
     * @param  array{exit_code?: int, stdout?: string, stderr?: string}  $result
     */
    private function notInstalledState(array $result): string
    {
        $output = self::output($result);
        foreach (self::NOT_INSTALLED_REASONS as $message => $state) {
            if (str_contains($output, $message)) {
                return $state;
            }
        }

        return $this->databaseState($output);
    }

    private function databaseState(string $isInstalledOutput): string
    {
        try {
            $probe = $this->cli->run(self::DB_PROBE);
        } catch (DatabaseClientMissing) {
            return self::STATE_NO_DB_CLIENT;
        }
        if (($probe['exit_code'] ?? 1) === self::COMMAND_NOT_FOUND_EXIT) {
            return self::STATE_NO_DB_CLIENT;
        }
        if (($probe['exit_code'] ?? 1) === 0) {
            return self::withoutPhpDiagnostics($isInstalledOutput) === ''
                ? self::STATE_NOT_INSTALLED
                : self::STATE_UNKNOWN;
        }

        return preg_match(self::MYSQL_CLIENT_ERROR_PATTERN, self::output($probe)) === 1
            ? self::STATE_DB_UNREACHABLE
            : self::STATE_UNKNOWN;
    }

    /**
     * @param  array{exit_code?: int, stdout?: string, stderr?: string}  $result
     */
    public static function output(array $result): string
    {
        return trim(($result['stderr'] ?? '')."\n".($result['stdout'] ?? ''));
    }

    public static function withoutPhpDiagnostics(string $output): string
    {
        $lines = array_filter(
            preg_split('/\R/', $output) ?: [],
            static fn (string $line): bool => trim($line) !== '' && preg_match(self::PHP_DIAGNOSTIC_PATTERN, ltrim($line)) !== 1,
        );

        return implode("\n", $lines);
    }

    /** Version from wp-includes/version.php; null when it cannot be read and core is not installed. */
    private function version(bool $installed): ?string
    {
        $result = $this->cli->run(['core', 'version']);
        if (($result['exit_code'] ?? 1) !== 0) {
            if (! $installed) {
                return null;
            }

            throw new Exception($this->cli->failureMessage($result));
        }
        $version = trim($result['stdout']);

        return $version !== '' ? $version : null;
    }

    /**
     * `wp core download`, never with --force, into the install directory the 409 check looked at: a directory that
     * already holds core is a 409, a container project a 422. WP-CLI creates a missing directory before asking
     * wordpress.org for the release, so a directory the download made is removed again while it is empty.
     *
     * @return array{version: string|null, locale: string, path: string}
     */
    public function download(?string $locale = null, ?string $version = null): array
    {
        $this->refuseContainerProject();
        $path = $this->cli->resolvePath();
        $this->refuseExistingCore($path);
        $existed = $this->cli->installDirectoryExists();
        try {
            $result = $this->downloadWithRetries(self::downloadArgs($locale, $version));
        } catch (Exception $e) {
            if ($existed === false) {
                $this->cli->removeEmptyInstallDirectory();
            }

            throw $e;
        }
        $this->announceInstall($path);
        $reported = self::reportedDownload($result['stdout']);

        return [
            'version' => $reported['version'] ?? $version,
            'locale' => $reported['locale'] ?? $locale ?? self::DEFAULT_LOCALE,
            'path' => $path,
        ];
    }

    /**
     * @param array{
     *     url: string,
     *     title: string,
     *     admin_user: string,
     *     admin_email: string,
     *     admin_password: string,
     *     skip_email?: bool,
     * } $fields
     * @return array{message: string}
     */
    public function install(array $fields): array
    {
        $args = [
            'core',
            'install',
            '--url='.$fields['url'],
            '--title='.$fields['title'],
            '--admin_user='.$fields['admin_user'],
            '--admin_email='.$fields['admin_email'],
            '--admin_password='.$fields['admin_password'],
        ];
        if (! empty($fields['skip_email'])) {
            $args[] = '--skip-email';
        }
        $result = $this->cli->runOrFail($args);
        $this->announceInstall($this->cli->installedPath());
        if (! $this->cli->runsInContainer()) {
            $this->prettyPermalinksIfLeftPlain();
        }
        if (! str_contains($result['stdout'], 'already installed')) {
            $this->refuseMissingAdministrator($fields['admin_user']);
        }

        return [
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * WordPress ignores its own refusal of the administrator, for a login or e-mail it does not accept, and WP-CLI
     * still reports the install a success, with no user on the site at all. A count that cannot be read leaves the
     * install's answer as it is.
     */
    private function refuseMissingAdministrator(string $login): void
    {
        $count = $this->cli->run(['user', 'list', '--role=administrator', '--format=count']);
        $lines = preg_split('/\R/', trim($count['stdout'])) ?: [];
        if ($count['exit_code'] !== 0 || trim((string) end($lines)) !== '0') {
            return;
        }

        throw new Exception(
            "WordPress was installed, but it created no administrator: it did not accept the login '{$login}' or its "
            .'e-mail address. Use a login of at most 60 characters with a letter or digit, and an e-mail address of at most '
            .'100 characters.'
        );
    }

    /**
     * WordPress enables pretty permalinks on install only when the new site can request itself, which fails behind a
     * self-signed certificate or without hairpin routing. Every PHP hosting webserver rewrites, so an install left
     * plain gets the structure WordPress would pick. Not in a project's own containers, whose webserver is the app's.
     * A failure here leaves the install as WordPress made it.
     */
    private function prettyPermalinksIfLeftPlain(): void
    {
        try {
            $current = $this->cli->run(['option', 'get', 'permalink_structure']);
            if ($current['exit_code'] !== 0 || trim($current['stdout']) !== '') {
                return;
            }
            $set = $this->cli->run(['rewrite', 'structure', self::PRETTY_PERMALINKS, '--hard']);
            $failure = $set['exit_code'] === 0 ? null : trim($set['stderr'] ?: $set['stdout']);
        } catch (\Throwable $e) {
            $failure = $e->getMessage();
        }
        if ($failure !== null) {
            try {
                Log::warning('WordPress was installed with plain permalinks; setting '.self::PRETTY_PERMALINKS." failed: {$failure}");
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Core versions newer than the installed one, from WP-CLI
     * `core check-update`; empty when WordPress is up to date.
     *
     * @return list<array{version: string, update_type: string, package_url: string}>
     */
    public function checkUpdate(): array
    {
        $result = $this->cli->runOrFail(['core', 'check-update', '--format=json']);
        if (trim($result['stdout']) === '') {
            return [];
        }

        /** @var list<array{version: string, update_type: string, package_url: string}> */
        return JsonOutput::decodeList($result['stdout']);
    }

    /**
     * The version the install has afterwards, which must be the release the requested version names, with its database
     * migrated (`core update-db`): WP-CLI answers "up to date" and installs nothing for a version it will not take.
     * `latest` updates to the newest release, `nightly` to WP-CLI's nightly build; an unpublishable value or a
     * downgrade is refused with 422. A failed update adds what {@see CoreUpdateFailure} finds to WP-CLI's message.
     *
     * @return array{version: string, message: string}
     */
    public function update(string $version): array
    {
        $this->refuseNotARelease($version);
        $this->refuseOlderThanInstalled($version);
        $result = (new Maintenance($this->cli))->keptAcross(fn (array $keep): array => $this->runUpdate($version, $keep));

        return [
            'version' => $this->reportedVersion($version),
            'message' => trim($result['stdout']),
        ];
    }

    /**
     * @param  list<string>  $keep  arguments from Maintenance::keptAcross()
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function runUpdate(string $version, array $keep = []): array
    {
        try {
            $result = $this->cli->runOrFail([...self::updateArgs($version), ...$keep]);
        } catch (Exception $e) {
            if (str_contains($e->getMessage(), self::RELEASE_NOT_FOUND_MESSAGE)) {
                throw self::notPublished($version);
            }

            throw new Exception($e->getMessage().(new CoreUpdateFailure($this->cli))->explain($e->getMessage()), $e->httpStatus);
        }
        $this->updateDatabase();

        return $result;
    }

    /**
     * `core update` replaces the files only; until the database is migrated to the new core's db_version, wp-admin
     * shows nothing but "Database Update Required". A multisite migrates every site, as Network Admin's upgrade does.
     */
    private function updateDatabase(): void
    {
        $args = ['core', 'update-db'];
        if ($this->cli->run(['core', 'is-installed', '--network'])['exit_code'] === 0) {
            $args[] = '--network';
        }
        $this->cli->runOrFail($args);
    }

    /** WordPress publishes release numbers and their pre-releases only, so no other value can be installed. */
    private function refuseNotARelease(string $version): void
    {
        if (! self::isRelease($version) && ! in_array($version, self::SPECIAL_VERSIONS, true)) {
            throw self::notPublished($version);
        }
    }

    private static function notPublished(string $version): Exception
    {
        return new Exception("WordPress does not publish core version {$version}, so nothing was updated.");
    }

    /** @return list<string> */
    private static function updateArgs(string $version): array
    {
        return $version === 'latest'
            ? ['core', 'update']
            : ['core', 'update', '--version='.$version];
    }

    private static function isRelease(string $version): bool
    {
        return preg_match(self::RELEASE_VERSION_PATTERN, $version) === 1;
    }

    /** The route updates: WordPress migrates its database up only, so an older core is refused, never forced on top. */
    private function refuseOlderThanInstalled(string $version): void
    {
        if (! self::isRelease($version)) {
            return;
        }
        $installed = $this->version(true);
        if ($installed === null || version_compare($installed, $version) <= 0) {
            return;
        }

        throw new Exception(
            "WordPress {$installed} is newer than {$version} and core is not downgraded, so nothing was updated.",
        );
    }

    /** A special version is answered by WP-CLI itself; a release number has to be the one installed afterwards. */
    private function reportedVersion(string $version): string
    {
        $current = $this->version(true);
        if (! self::isRelease($version)) {
            return $current ?? $version;
        }
        if ($current !== null && self::namesSameRelease($current, $version)) {
            return $current;
        }

        $found = $current ?? 'no version';

        throw new Exception("WordPress did not install {$version}: the site runs {$found}, so nothing was updated.");
    }

    /** The release a version names: wordpress.org serves 6.7 for 6.7.0, so WP-CLI installs that one. */
    private static function namesSameRelease(string $current, string $version): bool
    {
        return self::release($current) === self::release($version);
    }

    private static function release(string $version): string
    {
        return substr_count($version, '.') > 1 && str_ends_with($version, '.0')
            ? substr($version, 0, -2)
            : $version;
    }

    private function announceInstall(?string $path): void
    {
        if ($path !== null && $this->installed !== null) {
            ($this->installed)($path);
        }
    }

    private function refuseContainerProject(): void
    {
        if ($this->cli->runsInContainer()) {
            throw new Exception(
                'Downloading WordPress core applies only to PHP hosting projects. '
                    .'A project running in its own containers gets WordPress from its image.',
                422,
            );
        }
    }

    private function refuseExistingCore(string $path): void
    {
        if ($this->cli->installHasFile(self::VERSION_FILE)) {
            throw new Exception("WordPress core is already present in {$path}; it is not downloaded over it.", 409);
        }
    }

    /**
     * WP-CLI asks downloads.wordpress.org once, with a 10-second connect timeout, so a network failure is tried again
     * unless the attempt left core behind; any other failure is the answer at once.
     *
     * @param  list<string>  $args
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function downloadWithRetries(array $args): array
    {
        for ($attempt = 1; ; $attempt++) {
            $result = $this->cli->run($args);
            if ($result['exit_code'] === 0) {
                return $result;
            }
            $message = $this->cli->failureMessage($result);
            if (preg_match(self::TRANSIENT_DOWNLOAD_PATTERN, $message) !== 1) {
                throw new Exception($message);
            }
            if ($attempt >= self::DOWNLOAD_ATTEMPTS || $this->cli->installHasFile(self::VERSION_FILE)) {
                throw new Exception($message."\nWordPress could not be downloaded from wordpress.org in {$attempt} "
                    .'attempt(s): the connection failed or timed out. Try again later.');
            }
            try {
                Log::warning("WordPress download attempt {$attempt} failed, trying again: ".strtok($message, "\n"));
            } catch (\Throwable) {
            }
            $this->pauseBeforeRetry(self::DOWNLOAD_RETRY_DELAYS[$attempt - 1]);
        }
    }

    private function pauseBeforeRetry(int $seconds): void
    {
        if ($this->pause !== null) {
            ($this->pause)($seconds);

            return;
        }
        sleep($seconds);
    }

    /** @return list<string> */
    private static function downloadArgs(?string $locale, ?string $version): array
    {
        $args = ['core', 'download'];
        if ($locale !== null) {
            $args[] = '--locale='.$locale;
        }
        if ($version !== null) {
            $args[] = '--version='.$version;
        }

        return $args;
    }

    /**
     * Version and locale from WP-CLI's "Downloading WordPress 6.7.1 (en_US)..." line.
     *
     * @return array{version?: string, locale?: string}
     */
    private static function reportedDownload(string $stdout): array
    {
        if (preg_match('/^Downloading WordPress (\S+) \(([^)\s]+)\)/m', $stdout, $match) !== 1) {
            return [];
        }

        return ['version' => $match[1], 'locale' => $match[2]];
    }
}
