<?php

namespace App\Lib\Deploy\Workload;

use App\Models\User;

/**
 * Whether a project serves HTTP (`web`) or is a long-running process with no port, no route and no HTTP probe (`worker`).
 * The project's own setting is never guessed: the deploy records what it ran as, and everything after reads that.
 */
final class Workload
{
    public const WEB = 'web';

    public const WORKER = 'worker';

    public const VALUES = [self::WEB, self::WORKER];

    /** In the project's details: what the last deploy ran the project as. */
    public const DETAIL = 'deploy_workload';

    /** In the project's details: the compose services the last deploy ran as workers. */
    public const DETAIL_SERVICES = 'deploy_worker_services';

    /** In the project's details: it has no main domain because it ran as a worker, so running as web gives one back. */
    public const DETAIL_DOMAIN_WITHDRAWN = 'worker_domain_withdrawn';

    /**
     * In the project's details: it is served on the server's own address only (the engine-hosted panel), so its name is
     * only reserved, as a worker's is. A main domain added later serves it again.
     */
    public const DETAIL_HOST_ADDRESS_ONLY = 'served_on_host_address';

    public static function isValid(mixed $value): bool
    {
        return is_string($value) && in_array($value, self::VALUES, true);
    }

    /** What the project's last deploy ran as; before its first deploy, what the project asks for. */
    public static function deployed(User $user): string
    {
        $recorded = $user->getDetails()[self::DETAIL] ?? null;

        return self::isValid($recorded) ? $recorded : $user->getWorkload();
    }

    public static function domainWithdrawn(User $user): bool
    {
        return ($user->getDetails()[self::DETAIL_DOMAIN_WITHDRAWN] ?? false) === true;
    }

    public static function isWorker(User $user): bool
    {
        return self::deployed($user) === self::WORKER;
    }

    /** Served on the server's own address with no main domain of its own. */
    public static function servedOnHostAddress(User $user): bool
    {
        return ($user->getDetails()[self::DETAIL_HOST_ADDRESS_ONLY] ?? false) === true && $user->getMainDomain() === null;
    }

    /** No domain to publish or report on: a worker, or a project served on the server's own address only. */
    public static function hasNoDomain(User $user): bool
    {
        return self::isWorker($user) || self::servedOnHostAddress($user);
    }

    /** The project's domain as it is shown: none for a project whose name is only reserved. */
    public static function shownDomain(User $user): ?string
    {
        return self::hasNoDomain($user) ? null : $user->domain;
    }

    /**
     * The services judged by their process instead of HTTP: every one a worker project runs long, or those a web
     * project's app config marks.
     *
     * @return list<string>
     */
    public static function workerServices(User $user): array
    {
        $services = $user->getDetails()[self::DETAIL_SERVICES] ?? null;

        return is_array($services) ? array_values(array_filter($services, is_string(...))) : [];
    }
}
