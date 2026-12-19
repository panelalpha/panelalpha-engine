<?php

namespace App\Lib;

use App\Exceptions\ProblemException;
use App\Models\Domain;
use App\System;
use App\System\Privileged;
use App\System\Privileged\Arguments;
use App\System\Privileged\InvalidArgument;
use Illuminate\Container\Container;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class HttpAcmeChallengeStore
{
    /** ACME token = base64url alphabet, RFC 8555 §8.3 */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_-]+$/';

    /**
     * Key authorization body = token + '.' + base64url(SHA-256 JWK thumbprint).
     * Thumbprint is always 43 chars (RFC 8555 §8.1); token capped at 255 in the API.
     */
    public const MAX_CONTENT_LENGTH = 512;

    public const DEFAULT_TTL_HOURS = 24;

    /** Longer than any issuance, so a name being renamed onto, whose row is not saved yet, keeps its token. */
    public const ORPHAN_STALE_MINUTES = 60;

    private const ORPHANS_PER_REQUEST = 100;

    /** How long a domain's lock lives if its holder dies: longer than any change of its directory. */
    public const LOCK_SECONDS = 120;

    /** Tests shorten it with config `webserver.acme_challenge_lock_wait_seconds`. */
    public const LOCK_WAIT_SECONDS = 30;

    public const LOCK_CODE = 'acme_challenge_change_running';

    protected System $system;

    /** @var array<string, true> the domains whose lock this store holds, so a change inside another one goes ahead */
    private array $held = [];

    public function __construct(?System $system = null)
    {
        $this->system = $system ?? new System;
    }

    /**
     * Runs $work while no other change to the domain's challenges runs. A delete reads the directory as empty and then
     * removes it: a create in between had its token removed with it while it answered 201. The enabled or disabled
     * change each call reports is read under the lock too, so every change that turns the vhost's alias on or off is
     * reported once; the rebuild after it reads the directory again under the vhost lock.
     *
     * Without a cache to lock in (the store used outside the application), or one that cannot hold a lock at all (its
     * file written by root), the change goes ahead unlocked.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ProblemException 409 acme_challenge_change_running when the change before this one does not finish in time
     */
    public function locked(string $primaryDomain, callable $work): mixed
    {
        $key = 'acme-challenges:'.strtolower($primaryDomain);
        if (isset($this->held[$key]) || ! Container::getInstance()->bound('cache')) {
            return $work();
        }

        $lock = Cache::lock($key, self::LOCK_SECONDS);
        $locked = false;
        try {
            $locked = $lock->block((int) config('webserver.acme_challenge_lock_wait_seconds', self::LOCK_WAIT_SECONDS));
        } catch (LockTimeoutException) {
            throw ProblemException::conflict(
                'domain',
                self::LOCK_CODE,
                "Another change to the ACME challenges of {$primaryDomain} is still running; try again."
            );
        } catch (\Throwable $e) {
            Log::warning("Changing the ACME challenges of {$primaryDomain} without their lock: {$e->getMessage()}");
        }

        $this->held[$key] = true;
        try {
            return $work();
        } finally {
            unset($this->held[$key]);
            if ($locked) {
                $lock->release();
            }
        }
    }

    public function basePath(): string
    {
        return $this->system->engineDirPath().'/data/webserver/acme-challenges';
    }

    public function domainDir(string $primaryDomain): string
    {
        return $this->basePath().'/'.$primaryDomain;
    }

    public function challengePath(string $primaryDomain, string $token): string
    {
        $this->assertValidToken($token);

        return $this->domainDir($primaryDomain).'/'.$token;
    }

    /**
     * @return array{http_acme_challenges_enabled: bool, http_acme_challenges_dir: string}
     */
    public function templateVars(string $primaryDomain): array
    {
        $dir = $this->domainDir($primaryDomain);

        return [
            'http_acme_challenges_enabled' => $this->enabled($primaryDomain),
            'http_acme_challenges_dir' => $dir,
        ];
    }

    public function enabled(string $primaryDomain): bool
    {
        return count($this->listTokens($primaryDomain)) > 0;
    }

    /**
     * @return list<string>
     */
    public function listTokens(string $primaryDomain): array
    {
        $dir = $this->domainDir($primaryDomain);
        if (! $this->system->directoryExists($dir)) {
            return [];
        }

        $process = $this->system->runProcess(Privileged::files()->listAllNames($dir));
        if ($process->getExitCode() !== 0) {
            return [];
        }

        $tokens = [];
        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $name) {
            if ($name === '' || $name === '.' || $name === '..') {
                continue;
            }
            if (preg_match(self::TOKEN_PATTERN, $name)) {
                $tokens[] = $name;
            }
        }

        sort($tokens);

        return $tokens;
    }

    /**
     * @return list<array{token: string, content: string}>
     */
    public function list(string $primaryDomain): array
    {
        $result = [];
        foreach ($this->listTokens($primaryDomain) as $token) {
            $content = $this->get($primaryDomain, $token);
            if ($content === null) {
                continue;
            }
            $result[] = [
                'token' => $token,
                'content' => $content,
            ];
        }

        return $result;
    }

    public function get(string $primaryDomain, string $token): ?string
    {
        $this->assertValidToken($token);
        $path = $this->challengePath($primaryDomain, $token);
        $fs = $this->system->filesystem();
        if (! $fs->fileExists($path)) {
            return null;
        }

        return $fs->fileGetContents($path);
    }

    public function exists(string $primaryDomain, string $token): bool
    {
        $this->assertValidToken($token);

        return $this->system->filesystem()->fileExists($this->challengePath($primaryDomain, $token));
    }

    /**
     * @return array{became_enabled: bool}
     */
    public function put(string $primaryDomain, string $token, string $content): array
    {
        $this->assertValidToken($token);
        $this->assertValidContent($content);

        return $this->locked($primaryDomain, function () use ($primaryDomain, $token, $content): array {
            if ($this->exists($primaryDomain, $token)) {
                throw new InvalidArgumentException('Challenge token already exists');
            }

            $wasEnabled = $this->enabled($primaryDomain);
            $dir = $this->domainDir($primaryDomain);
            $fs = $this->system->filesystem();
            $fs->makeDirWithParents($dir);
            $fs->filePutContents($this->challengePath($primaryDomain, $token), $content, null, '644');

            return ['became_enabled' => ! $wasEnabled];
        });
    }

    /**
     * @return array{became_disabled: bool, deleted: bool}
     */
    public function delete(string $primaryDomain, string $token): array
    {
        $this->assertValidToken($token);
        $path = $this->challengePath($primaryDomain, $token);

        return $this->locked($primaryDomain, function () use ($primaryDomain, $path): array {
            if (! $this->system->filesystem()->fileExists($path)) {
                return ['became_disabled' => false, 'deleted' => false];
            }

            $wasEnabled = $this->enabled($primaryDomain);
            $this->system->exec(Privileged::files()->removeIfExists($path));
            $this->removeDomainDirIfEmpty($primaryDomain);

            return [
                'became_disabled' => $wasEnabled && ! $this->enabled($primaryDomain),
                'deleted' => true,
            ];
        });
    }

    /**
     * @return array{became_disabled: bool, deleted_count: int}
     */
    public function deleteAll(string $primaryDomain): array
    {
        return $this->locked($primaryDomain, function () use ($primaryDomain): array {
            $tokens = $this->listTokens($primaryDomain);
            if ($tokens === []) {
                return ['became_disabled' => false, 'deleted_count' => 0];
            }

            $this->deleteDomainDir($primaryDomain);

            return [
                'became_disabled' => true,
                'deleted_count' => count($tokens),
            ];
        });
    }

    public function deleteDomainDir(string $primaryDomain): void
    {
        $this->locked($primaryDomain, fn () => $this->deleteDomainDirs([$primaryDomain]));
    }

    /**
     * Every challenge of these domains, whoever wrote it: the broker makes each directory from the name. A name the
     * broker refuses as a hostname (over 253 octets) never had a directory, so it is left out rather than failing the
     * project's delete half-way.
     *
     * @param  list<string>  $primaryDomains
     */
    public function deleteDomainDirs(array $primaryDomains): void
    {
        $hostnames = array_values(array_filter($primaryDomains, self::isHostname(...)));
        if ($hostnames === []) {
            return;
        }
        $this->system->exec(Privileged::acmeChallenges()->removeChallenges(...$hostnames));
    }

    /**
     * Remove challenge files older than TTL, and the directory of a name no domain has once it is stale; returns the
     * domains whose ACME vhost block should be disabled. A domain whose challenges are being changed waits for the next prune.
     *
     * @return list<string>
     */
    public function prune(int $ttlHours = self::DEFAULT_TTL_HOURS): array
    {
        $base = $this->basePath();
        if (! $this->system->directoryExists($base)) {
            return [];
        }

        $mmin = max(1, $ttlHours * 60);
        $this->deleteExpired($base, $mmin);

        $domainsNeedingRebuild = [];
        $orphans = [];
        $process = $this->system->runProcess(Privileged::files()->listAllNames($base));
        if ($process->getExitCode() !== 0) {
            return [];
        }

        foreach (preg_split('/\R/', trim($process->getOutput())) ?: [] as $domainName) {
            if ($domainName === '' || $domainName === '.' || $domainName === '..') {
                continue;
            }

            if (! Domain::existsByName($domainName)) {
                $orphans[] = $domainName;

                continue;
            }

            try {
                if ($this->removedEmptyDomainDir($domainName)) {
                    $domainsNeedingRebuild[] = $domainName;
                }
            } catch (ProblemException) {
                continue;
            }
        }

        $this->removeStaleOrphans($orphans);

        return $domainsNeedingRebuild;
    }

    /**
     * A directory left by a domain that is gone answers for whoever is given the name next. One whose name is no
     * hostname was never a domain's, so it is left.
     *
     * @param  list<string>  $names
     */
    private function removeStaleOrphans(array $names): void
    {
        $hostnames = array_values(array_filter($names, self::isHostname(...)));
        foreach (array_chunk($hostnames, self::ORPHANS_PER_REQUEST) as $chunk) {
            $this->system->exec(Privileged::acmeChallenges()->removeStaleChallenges(self::ORPHAN_STALE_MINUTES, ...$chunk));
        }
    }

    private static function isHostname(string $name): bool
    {
        try {
            Arguments::hostname($name);

            return true;
        } catch (InvalidArgument) {
            return false;
        }
    }

    private function deleteExpired(string $base, int $mmin): void
    {
        $this->system->runProcess(Privileged::files()->deleteFilesTwoLevelsDownOlderThan($base, $mmin));
    }

    /** True when the domain's challenge directory existed with no token left, and was removed. */
    private function removedEmptyDomainDir(string $domainName): bool
    {
        return $this->locked($domainName, function () use ($domainName): bool {
            $dir = $this->domainDir($domainName);
            if (! $this->system->directoryExists($dir)) {
                return false;
            }

            if ($this->listTokens($domainName) !== []) {
                return false;
            }

            $this->deleteDomainDir($domainName);

            return true;
        });
    }

    public function assertValidToken(string $token): void
    {
        if ($token === '' || ! preg_match(self::TOKEN_PATTERN, $token)) {
            throw new InvalidArgumentException('Invalid ACME challenge token');
        }
    }

    public function assertValidContent(string $content): void
    {
        if ($content === '') {
            throw new InvalidArgumentException('Challenge content must not be empty');
        }
        if (strlen($content) > self::MAX_CONTENT_LENGTH) {
            throw new InvalidArgumentException('Challenge content exceeds maximum length');
        }
    }

    private function removeDomainDirIfEmpty(string $primaryDomain): void
    {
        if ($this->listTokens($primaryDomain) !== []) {
            return;
        }

        if ($this->system->directoryExists($this->domainDir($primaryDomain))) {
            $this->deleteDomainDir($primaryDomain);
        }
    }
}
