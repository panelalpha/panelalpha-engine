<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Exceptions\HostDiskFullException;
use App\Exceptions\ProblemException;
use App\Lib\Project\ClassicAppType;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Projects;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Raw WP-CLI invocation for a project's WordPress install, at the path bound on construction or, when null, the main
 * domain's document root on PHP hosting or the install a container's runner finds; a compose service may be bound.
 */
final class WpCli
{
    /** Where the engine's WordPress mounts the project's checkout in its container. */
    public const CONTAINER_PROJECT_DIR = '/var/www/html';

    /** On PHP hosting, WP-CLI's working directory: the home, mounted a second time. */
    private const PHP_HOSTING_WORKING_DIR = '/var/www';

    /** Run by WP-CLI before its command, so a file the command creates is its owner's alone from the start. */
    private const OWNER_ONLY_FILES = '--exec=umask(0077);';

    /**
     * Flags for the PHP that runs WP-CLI: reading wp-config.php, it exhausts PCRE's JIT stack on a value of 4095 bytes
     * and its recursion depth on a longer one, and then lists no entry at all.
     */
    public const PHP_FLAGS = ['-d', 'pcre.jit=0', '-d', 'pcre.recursion_limit=1000000'];

    /**
     * Run by WP-CLI before WordPress loads, as an `--exec`: the deprecation notices PHP raises about WP-CLI's own code
     * (the phar at $phar, older than the PHP that runs it) are dropped. With WP_DEBUG_LOG on, WP-CLI points PHP's
     * error log at the site's debug.log, so every run filled the site's log with them and hid the site's own lines.
     * A deprecation in WordPress, a plugin or a theme is still logged; plain PHP syntax, so any PHP that runs WP-CLI reads it.
     */
    public static function ownDeprecationsDropped(string $phar): string
    {
        $inPhar = var_export('phar://'.$phar.'/', true);

        return 'set_error_handler(function ($level, $message, $file = \'\') { return strpos((string) $file, '.$inPhar.') === 0; }, E_DEPRECATED | E_USER_DEPRECATED);';
    }

    /** How long the upgrader lock lives if its holder dies; longer than the slowest core update it covers. */
    public const UPGRADER_LOCK_SECONDS = 900;

    /** How long an install or update waits for the one before it; tests shorten it with config `wordpress.upgrader_lock_wait_seconds`. */
    public const UPGRADER_LOCK_WAIT_SECONDS = 300;

    /**
     * The commands that run WordPress's upgrader, by their command words: `language` names the kind first.
     *
     * @var array<string, list<string>>
     */
    private const UPGRADER_COMMANDS = [
        'plugin' => ['install', 'update'],
        'theme' => ['install', 'update'],
        'core' => ['update'],
        'language' => ['install', 'update'],
    ];

    /**
     * The commands that remove a plugin's or theme's files. Beside an update of the same item, both would report
     * success and leave the item gone, so they wait for the upgrader lock too.
     *
     * @var array<string, list<string>>
     */
    private const REMOVE_COMMANDS = [
        'plugin' => ['delete', 'uninstall'],
        'theme' => ['delete'],
    ];

    /** @var array<string, true> the upgrader locks this process holds, so a command run inside another does not wait for itself */
    private static array $heldUpgraderLocks = [];

    public function __construct(
        private User $user,
        private ?string $path = null,
        private ?System $system = null,
        private ?string $service = null,
        private bool $skipPlugins = false,
    ) {}

    public static function for(
        User $user,
        ?string $path = null,
        ?System $system = null,
        ?string $service = null,
        bool $skipPlugins = false,
    ): self {
        return new self($user, $path, $system, $service, $skipPlugins);
    }

    /**
     * @param  list<string>  $args
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function run(array $args): array
    {
        if ($this->service !== null && ! $this->runsInContainer()) {
            throw new Exception('service applies only to WordPress in the project\'s own containers.');
        }
        $locked = self::runsUpgrader($args) || self::removesExtension($args);
        $args = $this->mergePath($this->withSkips($args));
        $result = $locked
            ? $this->oneUpgraderAtATime(fn (): array => $this->project()->runWpCli($args, $this->service))
            : $this->project()->runWpCli($args, $this->service);
        self::failIfHostDiskFull($result);
        $this->scheduleReloadAfterCacheFlush($args, $result);

        return self::withValidUtf8($result);
    }

    /**
     * WP-CLI never started: docker could not start its process on a full host disk.
     *
     * @param  array{exit_code: int, stdout: string, stderr: string}  $result
     */
    private static function failIfHostDiskFull(array $result): void
    {
        $output = $result['stderr']."\n".$result['stdout'];
        if ($result['exit_code'] !== 0 && HostDiskFullException::inDockerOutput($output)) {
            throw new Exception(HostDiskFullException::MESSAGE, HostDiskFullException::STATUS);
        }
    }

    /**
     * WP-CLI prints what the site holds: a `db query` or `eval` of bytes that are not UTF-8, or an import error quoting
     * them, made every answer carrying the output a 500, since JSON cannot hold them. Each such byte reads as U+FFFD.
     *
     * @param  array{exit_code: int, stdout: string, stderr: string}  $result
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private static function withValidUtf8(array $result): array
    {
        foreach ($result as $key => $value) {
            if (($key === 'stdout' || $key === 'stderr') && ! mb_check_encoding($value, 'UTF-8')) {
                $result[$key] = (string) json_decode((string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
            }
        }

        return $result;
    }

    /**
     * Whether the command installs or updates through WordPress's upgrader. Every such run starts by emptying the
     * site's wp-content/upgrade/ (WP_Upgrader::unpack_package), where the others unpack their packages, so two of them
     * at once can delete each other's package halfway: of five plugin installs sent together, one was never installed.
     *
     * @param  list<string>  $args
     */
    public static function runsUpgrader(array $args): bool
    {
        $words = array_values(array_filter($args, static fn (string $arg): bool => ! str_starts_with($arg, '-')));
        $command = $words[0] ?? '';
        $action = $command === 'language' ? ($words[2] ?? '') : ($words[1] ?? '');

        return in_array($action, self::UPGRADER_COMMANDS[$command] ?? [], true);
    }

    /**
     * Whether the command removes a plugin's or theme's files ({@see REMOVE_COMMANDS}).
     *
     * @param  list<string>  $args
     */
    private static function removesExtension(array $args): bool
    {
        $words = array_values(array_filter($args, static fn (string $arg): bool => ! str_starts_with($arg, '-')));

        return in_array($words[1] ?? '', self::REMOVE_COMMANDS[$words[0] ?? ''] ?? [], true);
    }

    /**
     * One install or update at a time per project ({@see runsUpgrader()}); one still waiting after
     * {@see UPGRADER_LOCK_WAIT_SECONDS} is answered 409, never run on top of the other.
     *
     * @param  callable(): array{exit_code: int, stdout: string, stderr: string}  $work
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function oneUpgraderAtATime(callable $work): array
    {
        // The code-only unit tests run with no application, so with no cache to hold the lock in.
        if (! app()->bound('cache')) {
            return $work();
        }
        $key = self::upgraderLockKey($this->user->username);
        // Inside another install of this process the lock is already held.
        if (isset(self::$heldUpgraderLocks[$key])) {
            return $work();
        }
        $wait = (int) config('wordpress.upgrader_lock_wait_seconds', self::UPGRADER_LOCK_WAIT_SECONDS);

        try {
            return Cache::lock($key, self::UPGRADER_LOCK_SECONDS)->block($wait, static function () use ($key, $work): array {
                self::$heldUpgraderLocks[$key] = true;
                try {
                    return $work();
                } finally {
                    unset(self::$heldUpgraderLocks[$key]);
                }
            });
        } catch (LockTimeoutException) {
            throw new Exception(
                "Another WordPress install or update is still running on project '{$this->user->username}'; try again when it has finished.",
                409,
            );
        }
    }

    public static function upgraderLockKey(string $project): string
    {
        return 'wp-upgrader:'.strtolower($project);
    }

    /**
     * Run WP-CLI and throw on a non-zero exit, so a named operation fails as an exception (HTTP error), never as a 200
     * body with exit_code; the raw command keeps run().
     *
     * @param  list<string>  $args
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function runOrFail(array $args): array
    {
        $result = $this->run($args);
        if (($result['exit_code'] ?? 1) !== 0) {
            throw $this->failure($result);
        }

        return $result;
    }

    /**
     * What a failed run is reported as: {@see QuotaExceeded} when the disk or inode limit stopped it, else its own output.
     *
     * @param  array{exit_code?: int, stdout?: string, stderr?: string}  $result
     */
    public function failure(array $result): Exception
    {
        if (QuotaExceeded::in(($result['stderr'] ?? '')."\n".($result['stdout'] ?? ''))) {
            return new QuotaExceeded;
        }

        return new Exception($this->failureMessage($result));
    }

    /**
     * A caller's value for a positional argument. WP-CLI reads any argument
     * starting with '-' as an option wherever it stands, and 2.8.1 ignores '--'.
     */
    public static function positional(string $value): string
    {
        if (str_starts_with($value, '-')) {
            throw new Exception("'{$value}' starts with '-', which WP-CLI would read as an option.");
        }

        return $value;
    }

    /**
     * A caller's file as WP-CLI is to get it: on PHP hosting absolute in the project home, in its containers below the
     * checkout's mount or relative to the install, WP-CLI's working dir; `..` is resolved first, so it cannot lead out.
     *
     * @throws ProblemException 422 on $field for any other path
     */
    public function projectFile(string $field, string $file): string
    {
        return $this->runsInContainer() ? $this->containerFile($field, $file) : $this->homeFile($field, $file);
    }

    /**
     * The database and user a wp-config.php is to name, as the project's MySQL routes stored them when the caller
     * left out the project prefix those routes add.
     *
     * @return array{string, string}
     */
    public function storedDatabaseLogin(string $database, string $user): array
    {
        return [$this->user->storedMysqlDatabase($database), $this->user->storedMysqlUser($user)];
    }

    /**
     * {@see projectFile()} for a file WP-CLI creates: on PHP hosting the top of the home belongs to root, so the
     * account can write only in a folder below it. A file inside the home is judged only once the install is found,
     * so a project without one says so first.
     *
     * @throws \RuntimeException when PHP hosting has no install to run in
     * @throws ProblemException 422 on $field for a file directly in the home
     */
    public function writableProjectFile(string $field, string $file): string
    {
        $path = $this->projectFile($field, $file);
        $install = $this->installedPath();
        $home = rtrim($this->project()->homeDirPath(), '/');
        if ($install !== null && dirname($path) === $home) {
            throw ProblemException::one($field, $field.'_in_home_root', "The top of the project home {$home} belongs to root, so {$path} cannot be written; choose a file in a folder below it, such as a domain folder.");
        }

        return $path;
    }

    /**
     * WP-CLI's own output of a failed run. PHP warnings, notices and deprecations a plugin, a theme or WP-CLI's bundled
     * libraries print on the way (`Deprecated: … in phar:///…/wp-cli.phar/… on line 84`) are left out: they are not why
     * the command failed, and they show the caller the server's internal paths.
     *
     * @param  array{exit_code?: int, stdout?: string, stderr?: string}  $result
     */
    public function failureMessage(array $result): string
    {
        $parts = [];
        foreach (['stderr', 'stdout'] as $key) {
            $chunk = trim(JsonOutput::stripNoise(self::withoutControlCharacters((string) ($result[$key] ?? ''))));
            if ($chunk !== '') {
                $parts[] = $chunk;
            }
        }

        return $parts !== [] ? implode("\n", $parts) : 'WP-CLI command failed.';
    }

    /** Drops terminal controls such as the bell mysqldump rings before an error, keeping line breaks and tabs. */
    private static function withoutControlCharacters(string $text): string
    {
        return (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text);
    }

    /**
     * Absolute WP-CLI --path inside the project home: the bound path read as the file manager reads one (absolute or
     * relative to the home), else the directory WordPress was installed into, else the main-domain docroot.
     */
    public function resolvePath(): string
    {
        if (is_string($this->path) && $this->path !== '') {
            return $this->homePath($this->path);
        }

        $installed = ClassicAppType::installPathOf($this->user);
        if ($installed !== null) {
            return $installed;
        }

        $domain = $this->user->getMainDomain();
        if ($domain === null) {
            throw new \RuntimeException("Project '{$this->user->username}' has no main domain.");
        }

        return $this->absoluteDocumentRoot($domain);
    }

    /**
     * Absolute WP-CLI --path for a specific domain's document root
     * (used by the deprecated domain:wp-cli adapter).
     */
    public function resolveDomainPath(Domain $domain): string
    {
        return $this->absoluteDocumentRoot($domain);
    }

    /**
     * Adds --path unless the args carry one, as PhpRuntime::runWpCli does: in a container the bound path as the container
     * sees it, absolute or relative to its working directory, or none, so the runner finds the install.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    public function mergePath(array $args): array
    {
        foreach ($args as $arg) {
            if (is_string($arg) && Str::startsWith($arg, '--path=')) {
                return $args;
            }
        }

        if ($this->runsInContainer()) {
            if (is_string($this->path) && $this->path !== '') {
                $args[] = '--path='.$this->path;
            }

            return $args;
        }

        $args[] = '--path='.$this->resolvePath();

        return $args;
    }

    /**
     * A fatal error in one plugin or theme then blocks no operation that does not need them loaded.
     *
     * @param  list<string>  $args
     * @return list<string>
     */
    private function withSkips(array $args): array
    {
        if (! $this->skipPlugins) {
            return $args;
        }

        foreach (['--skip-plugins', '--skip-themes'] as $flag) {
            if (! in_array($flag, $args, true)) {
                $args[] = $flag;
            }
        }

        return $args;
    }

    /** Whether every run adds --skip-plugins --skip-themes. */
    public function skipsPlugins(): bool
    {
        return $this->skipPlugins;
    }

    /** Whether the PHP hosting install directory holds this file, as the account sees it. */
    public function installHasFile(string $relativePath): bool
    {
        return $this->project()->fileManager()->isFile(self::installPath($relativePath));
    }

    /** Whether the install directory is there as the account sees it, or null when that cannot be read. */
    public function installDirectoryExists(): ?bool
    {
        try {
            return $this->project()->fileManager()->exists($this->resolvePath());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Removes the install directory while it holds nothing. Only what WP-CLI made for a command that then failed goes
     * this way, so a directory that cannot be read or removed is logged and the command's own failure stays the answer.
     */
    public function removeEmptyInstallDirectory(): void
    {
        try {
            $files = $this->project()->fileManager();
            $path = $this->resolvePath();
            if ($files->list($path, true, 1)['total'] === 0) {
                $files->remove($path, true);
            }
        } catch (\Throwable $e) {
            Log::warning("{$this->user->username}: could not remove the empty WordPress directory a failed command left: ".$e->getMessage());
        }
    }

    /**
     * On PHP hosting no other account can read the file at any moment: umask 077, and a file `--force` replaces is
     * made 600 before the write and after. A container project keeps its image's mode.
     *
     * @param  list<string>  $options
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    public function createConfigFile(array $options): array
    {
        if ($this->runsInContainer()) {
            return $this->runOrFail(['config', 'create', ...$options]);
        }

        if (in_array('--force', $options, true) && $this->installHasFile('wp-config.php')) {
            $this->restrictConfigFile();
        }
        $result = $this->runOrFail(['config', 'create', ...$options, self::OWNER_ONLY_FILES]);
        $this->restrictConfigFile();

        return $result;
    }

    private function restrictConfigFile(): void
    {
        $this->project()->fileManager()->chmod($this->installPath('wp-config.php'), '600');
    }

    private function installPath(string $relativePath): string
    {
        return rtrim($this->resolvePath(), '/').'/'.ltrim($relativePath, '/');
    }

    /** WordPress in the project's own containers rather than on PHP hosting. */
    /** Names the install this runner works on, as asked for, for a lock held across several of its commands. */
    public function installKey(): string
    {
        return implode(':', [strtolower((string) $this->user->username), $this->path ?? '', $this->service ?? '']);
    }

    public function runsInContainer(): bool
    {
        return Projects::isDind($this->user);
    }

    /**
     * The absolute directory WordPress is installed in on PHP hosting; null in the project's own containers, where the
     * runner finds it.
     */
    public function installedPath(): ?string
    {
        return $this->runsInContainer() ? null : $this->resolvePath();
    }

    private function homePath(string $path): string
    {
        try {
            return rtrim($this->project()->resolvePath($path), '/');
        } catch (ValidationException) {
            throw new Exception("The path {$path} does not name a directory inside the project home.");
        }
    }

    /** WP-CLI's container mounts the home at its own path, and at its working directory /var/www. */
    private function homeFile(string $field, string $file): string
    {
        $home = rtrim($this->project()->homeDirPath(), '/');
        $inHome = self::normalised(self::homeRelative($file, $home));
        if ($inHome === null || $inHome === '') {
            throw self::outsideProject($field, "The {$field} must be inside the project home {$home}, absolute or relative to it; {$file} is not.");
        }

        return $home.'/'.$inHome;
    }

    /** As the file manager reads a path: below /var/www or the home's own path, else relative to the home, a leading / or not. */
    private static function homeRelative(string $file, string $home): string
    {
        foreach ([self::PHP_HOSTING_WORKING_DIR, $home] as $root) {
            if ($file === $root || str_starts_with($file, $root.'/')) {
                return substr($file, strlen($root) + 1);
            }
        }

        return ltrim($file, '/');
    }

    private function containerFile(string $field, string $file): string
    {
        $path = self::normalised($file);
        $relative = $path !== null && $path !== '' && ! str_starts_with($path, '/');
        if ($path === null || (! $relative && ! self::isBelow($path, self::CONTAINER_PROJECT_DIR))) {
            throw self::outsideProject($field, "The {$field} must be below ".self::CONTAINER_PROJECT_DIR
                .", where the project is mounted in its container, or relative to the WordPress directory; {$file} is neither.");
        }

        return $path;
    }

    /** `.` and `..` resolved by name; null when `..` would climb above where the path starts. */
    private static function normalised(string $path): ?string
    {
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part !== '..') {
                $parts[] = $part;

                continue;
            }
            if ($parts === []) {
                return null;
            }
            array_pop($parts);
        }

        return (str_starts_with($path, '/') ? '/' : '').implode('/', $parts);
    }

    /** Strictly below, by whole segments: `/home/alice2` is not below `/home/alice`. */
    private static function isBelow(string $path, string $dir): bool
    {
        return str_starts_with($path, rtrim($dir, '/').'/');
    }

    private static function outsideProject(string $field, string $message): ProblemException
    {
        return ProblemException::one($field, $field.'_outside_project', $message);
    }

    private function absoluteDocumentRoot(Domain $domain): string
    {
        return $this->project()->homeDirPath().$domain->getDocumentRoot();
    }

    /** A System given on construction fakes the webserver in tests; production builds one on demand. */
    private function system(): System
    {
        return $this->system ??= new System;
    }

    private function project(): Project
    {
        return $this->user->project($this->system());
    }

    /**
     * After a named or raw `cache flush` exits 0 on OpenLiteSpeed, schedule a background webserver reload, from run() so
     * both paths share it. A failure to schedule is logged and does not fail the call.
     *
     * @param  list<string>  $args
     * @param  array{exit_code?: int, stdout?: string, stderr?: string}  $result
     */
    private function scheduleReloadAfterCacheFlush(array $args, array $result): void
    {
        try {
            $cachePos = null;
            foreach ($args as $i => $a) {
                if ($a === 'cache') {
                    $cachePos = $i;
                    break;
                }
            }
            if ($cachePos === null || ! isset($args[$cachePos + 1]) || $args[$cachePos + 1] !== 'flush') {
                return;
            }
            if (($result['exit_code'] ?? 1) !== 0) {
                return;
            }

            $system = $this->system();
            if ($system->webserver()->phpServingWebserver() === 'openlitespeed') {
                $system->webserver()->schedulePhpServerReloadInBackground();
            }
        } catch (\Exception $e) {
            Log::warning('Failed to schedule webserver reload after wp cache flush', [
                'username' => $this->user->username,
                'args' => $args,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
