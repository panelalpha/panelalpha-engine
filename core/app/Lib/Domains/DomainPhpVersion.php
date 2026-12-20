<?php

namespace App\Lib\Domains;

use App\Exceptions\ProblemException;
use App\Lib\Deploy\DeployLog\ProcessIdentity;
use App\Lib\Project\ProjectCreator;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\PhpCli;
use Illuminate\Cache\Lock as CacheLock;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Switches a domain to another installed PHP version and rebuilds what serves it.
 *
 * One change per account at a time: the handler scripts and services are the account's, so two changes sent together
 * rewrote and restarted them over each other and left the account with no PHP worker (503) until the next change.
 */
class DomainPhpVersion
{
    /** How long the lock lives if its holder dies; longer than a rebuild, a service sync and a reload. */
    public const int LOCK_SECONDS = 300;

    public const string CONFLICT = 'Another PHP version change is still running for this project; try again when it has finished.';

    /** The code for a domain renamed or deleted while the change waited for the project's domain lock. */
    public const string DOMAIN_CHANGED = 'domain_changed';

    /**
     * The webserver reload reports nothing back; reloadWebserver() logs a pending one. The change runs under the
     * project's {@see DomainSetLock}, as a main domain rename and a domain delete do: a change that loaded the old row
     * would save it after the rename replaced it, and write its vhost back.
     *
     * @throws \RuntimeException when the new version's handler does not start; the domain stays on its old version
     * @throws ValidationException when the version is not installed or the project is not PHP hosting
     * @throws ConflictHttpException (409) while another change of the same account runs
     * @throws ProblemException (409 webserver_switching) while the PHP webserver is being switched; (409 domain_changed) when
     *                          the domain was renamed or deleted meanwhile; (409 domain_change_running) while another
     *                          change of the project's domains outlasts the wait
     */
    public function set(Domain $domain, string $version): void
    {
        $system = app(System::class);
        $this->ensureInstalled($system, $version);
        $this->ensurePhpHosting($system, $domain);
        // A webserver switch rebuilds every account from what is stored, which would overwrite or half-write a change
        // sent meanwhile, so it waits until the switch has ended, as a new project does.
        ProjectCreator::refuseWhileWebserverSwitches();

        $lock = self::take($domain->getUser());
        if ($lock === null) {
            throw new ConflictHttpException(self::CONFLICT);
        }

        try {
            DomainSetLock::hold($domain->getUser(), function () use ($system, $domain, $version): void {
                if (! Domain::query()->whereKey($domain->getKey())->exists()) {
                    throw ProblemException::conflict('domain', self::DOMAIN_CHANGED, "{$domain->domain} was renamed or "
                        .'deleted while this change waited, so its PHP version was not changed. Read the domains again.');
                }
                $domain->refresh();
                $this->setHeld($system, $domain, $version);
            });
        } finally {
            $lock->release();
        }
    }

    private function setHeld(System $system, Domain $domain, string $version): void
    {
        $previous = $domain->getDetails()['php_version'] ?? null;
        $domain->setPhpVersion($version);
        $domain->save();
        $project = $domain->getUser()->project();
        $project->syncPhpHandlersScripts();
        $this->startNewHandler($project, $domain, $previous, $version);

        // Only once the new handler serves are the vhosts pointed at it, and only once the webserver has loaded
        // them is the old one stopped, after the requests it is serving.
        $domain->projectDomain()->rebuild();
        $this->pointPhpCli($domain);
        $system->reloadWebserver();
        $project->retireServices();
        $this->stopLeftoverHandler($project, $domain, $previous, $version);
    }

    /**
     * A handler that does not start puts the stored version back and stops what it started; the vhosts still point at
     * the old handler, which never stopped.
     */
    private function startNewHandler(Project $project, Domain $domain, ?string $previous, string $version): void
    {
        try {
            $project->startPhpHandler($version);
        } catch (\RuntimeException $e) {
            $domain->setDetails(['php_version' => $previous]);
            $domain->save();
            // The services are written from the account's domains, loaded with the new version.
            $domain->getUser()->unsetRelation('domains');
            $project->syncPhpHandlersScripts();
            $project->retireServices();
            throw $e;
        }
    }

    /**
     * The retire stops only what runs as a service; a master of the old version started any other way kept serving
     * it, with nothing left to stop it. Best-effort: the switch itself is done, so a failure is only logged.
     */
    private function stopLeftoverHandler(Project $project, Domain $domain, ?string $previous, string $version): void
    {
        if ($previous === null || $previous === $version) {
            return;
        }
        foreach ($domain->getUser()->domains()->get() as $other) {
            if ($other->getPhpVersion() === $previous) {
                return;
            }
        }
        try {
            $project->stopLeftoverPhpHandler($previous);
        } catch (\Throwable $e) {
            Log::warning("Could not stop the PHP {$previous} handler of {$domain->getUser()->username}: ".$e->getMessage());
        }
    }

    /**
     * The account's `php` follows its main domain's version ({@see PhpCli}), so its cron jobs and shell run what the site
     * runs. Best-effort: a stopped account gets it at boot, and a failure is only logged.
     */
    private function pointPhpCli(Domain $domain): void
    {
        $runtime = $domain->getUser()->project()->runtime();
        if (! $runtime instanceof PhpHosting) {
            return;
        }
        try {
            (new PhpCli($runtime))->apply();
        } catch (\Throwable $e) {
            Log::warning("Could not point the php command of {$domain->getUser()->username} at its PHP version: ".$e->getMessage());
        }
    }

    public static function lockKey(User $user): string
    {
        return "domain-php-version:{$user->id}";
    }

    /**
     * The account's lock, held by this process, or null while a live one holds it. It names the process that took it,
     * so a lock left by a worker that died (a killed php-fpm worker, a core restart) is taken over at once rather than
     * refusing every change until it expires; a holder that names no process is waited out.
     */
    public static function take(User $user): ?Lock
    {
        $key = self::lockKey($user);
        $owner = self::processOwner();
        $lock = Cache::lock($key, self::LOCK_SECONDS, $owner);
        if ($lock->get()) {
            return $lock;
        }
        if (! self::holderIsGone(Cache::lock($key))) {
            return null;
        }
        Cache::lock($key)->forceRelease();
        $retry = Cache::lock($key, self::LOCK_SECONDS, $owner);

        return $retry->get() ? $retry : null;
    }

    /** `<pid>:<start time>` of this process, or a random owner where the process table cannot be read. */
    private static function processOwner(): string
    {
        $pid = (int) getmypid();
        $start = $pid > 0 ? ProcessIdentity::startTime($pid) : null;

        return $start === null ? bin2hex(random_bytes(16)) : "{$pid}:{$start}";
    }

    /** The holder is read from the store: the contract offers only this instance's own owner, not the one holding it. */
    private static function holderIsGone(Lock $lock): bool
    {
        if (! $lock instanceof CacheLock) {
            return false;
        }
        $owner = (new \ReflectionMethod($lock, 'getCurrentOwner'))->invoke($lock);
        if (! is_string($owner) || preg_match('/^(\d+):(\d+)$/', $owner, $m) !== 1) {
            return false;
        }

        return ! ProcessIdentity::isStillRunning((int) $m[1], $m[2]);
    }

    /**
     * @throws ValidationException
     */
    private function ensureInstalled(System $system, string $version): void
    {
        $versions = $system->php()->listAvailablePhpVersions();

        // Strict: PHP's `==` takes "8" for "8.0" and "8.20" for "8.2", which named an lsphp that does not exist.
        if (! in_array($version, $versions, true)) {
            throw ValidationException::withMessages([
                'version' => 'Invalid value',
            ]);
        }
    }

    /** Whether the domain's PHP version is the engine's to set: on PHP hosting only, never in a dind app's image. */
    public static function applies(System $system, Domain $domain): bool
    {
        return $domain->getUser()->project($system)->runtime() instanceof PhpHosting;
    }

    /**
     * A dind app runs PHP from its own image, so a stored version would change nothing it reads.
     *
     * @throws ValidationException
     */
    private function ensurePhpHosting(System $system, Domain $domain): void
    {
        if (! self::applies($system, $domain)) {
            throw ValidationException::withMessages([
                'version' => 'The PHP version applies only to PHP hosting projects. '
                    .'A dind project runs PHP from its own image; set it there.',
            ]);
        }
    }
}
