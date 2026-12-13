<?php

namespace App\Lib\Ssl;

use App\Exceptions\ProblemException;
use Illuminate\Support\Facades\Cache;

/**
 * One certificate order per domain name at a time, and no delete of the domain while one runs.
 *
 * Parallel orders race on the challenge directory, and each failed attempt counts against the authority's
 * five-failures-an-hour limit for the name. An order that outlives a delete would put the certificate files and the
 * vhost back.
 */
final class CertificateOrderLock
{
    /** How long a lock lives if its holder dies; longer than an order (the ACME client gives up well before). */
    public const int SECONDS = 600;

    public const string CODE = 'certificate_order_running';

    /** The refusal while the lock is held by a delete of the domain, not by an order. */
    public const string DELETE_CODE = 'domain_delete_running';

    /**
     * Runs $work while no other order or delete of the domain runs; refuses at once with 409 when one does.
     *
     * A delete holds the same lock and marks itself, so the refusal names what runs.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ProblemException 409 certificate_order_running, or domain_delete_running while a delete holds the lock
     */
    public static function hold(string $domain, string $refusal, callable $work, bool $delete = false): mixed
    {
        $deleteLock = $delete ? Cache::lock(self::deleteLockKey($domain), self::SECONDS) : null;
        if ($deleteLock !== null && ! $deleteLock->get()) {
            throw ProblemException::conflict('domain', self::DELETE_CODE, "A delete of {$domain} is already running.");
        }

        $lock = Cache::lock(self::key($domain), self::SECONDS);
        if (! $lock->get()) {
            $deleteLock?->release();
            if (Cache::has(self::deleteKey($domain))) {
                throw ProblemException::conflict('domain', self::DELETE_CODE, "A delete of {$domain} is already running.");
            }
            throw ProblemException::conflict('domain', self::CODE, $refusal);
        }

        try {
            if ($delete) {
                Cache::put(self::deleteKey($domain), true, self::SECONDS);
            }

            return $work();
        } finally {
            if ($delete) {
                Cache::forget(self::deleteKey($domain));
            }
            $lock->release();
            $deleteLock?->release();
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ProblemException 409 certificate_order_running or domain_delete_running
     */
    public static function forOrder(string $domain, callable $work): mixed
    {
        return self::hold($domain, "A certificate order for {$domain} is already running; wait for it to finish.", $work);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     *
     * @throws ProblemException 409 certificate_order_running or domain_delete_running
     */
    public static function forDelete(string $domain, callable $work): mixed
    {
        return self::hold($domain, "A certificate order for {$domain} is running; delete the domain when it has finished.", $work, true);
    }

    public static function key(string $domain): string
    {
        return 'certificate-order:'.strtolower($domain);
    }

    /**
     * Held by a delete for its whole run, before it takes {@see key()}; only deletes take it, so a second delete is
     * named as one even before the first has written its mark.
     */
    public static function deleteLockKey(string $domain): string
    {
        return 'certificate-order-delete-lock:'.strtolower($domain);
    }

    /** Present while a delete holds {@see key()}; it lives as long as the lock if the delete dies. */
    public static function deleteKey(string $domain): string
    {
        return 'certificate-order-delete:'.strtolower($domain);
    }
}
