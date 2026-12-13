<?php

namespace App\Lib\Ssl;

use App\Models\Domain as DomainModel;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project\Domain;
use Illuminate\Support\Facades\Log;

/**
 * The certificate a main-domain rename leaves on the name it moves away from, for a caller that adds that name back,
 * or renames the main domain to it, moments later. Only inside that window does the name find it again; added any
 * later, the name's leftover material is discarded and it gets a certificate of its own. A name not added back by then
 * has its material, private key included, removed by `ssl:kept:prune`.
 *
 * A project keeps one name at a time. The name a newer rename displaces has its material removed at once, unless it
 * is one of the project's domains again: once displaced, nothing would ever prune it.
 */
final class KeptCertificate
{
    public const DETAIL = 'kept_certificate';

    public const SECONDS = 600;

    public static function keep(User $user, string $domain): void
    {
        $displaced = self::keptDomain($user);
        $user->setDetails([self::DETAIL => [
            'domain' => strtolower($domain),
            'until' => now()->addSeconds(self::SECONDS)->getTimestamp(),
        ]]);

        if ($displaced === null || strcasecmp($displaced, $domain) === 0) {
            return;
        }
        try {
            self::discard(app(System::class), $user, $displaced);
        } catch (\Throwable $e) {
            // The delete or rename itself is done; a leftover file must not turn it into an error.
            Log::warning("The certificate kept for {$displaced} was not removed: {$e->getMessage()}", ['project' => $user->username]);
        }
    }

    /** The name whose window has passed, or null while it is open or nothing is kept. */
    public static function expiredDomain(User $user): ?string
    {
        $kept = $user->getDetails()[self::DETAIL] ?? null;
        if (! is_array($kept) || (string) ($kept['domain'] ?? '') === '') {
            return null;
        }

        return (int) ($kept['until'] ?? 0) < now()->getTimestamp() ? (string) $kept['domain'] : null;
    }

    public static function forget(User $user): void
    {
        $user->setDetails([self::DETAIL => null]);
    }

    public static function isKeptFor(User $user, string $domain): bool
    {
        $kept = $user->getDetails()[self::DETAIL] ?? null;

        return is_array($kept)
            && strcasecmp((string) ($kept['domain'] ?? ''), $domain) === 0
            && (int) ($kept['until'] ?? 0) >= now()->getTimestamp();
    }

    /**
     * Removes the certificate and key $domain kept, unless the name is one of the project's domains again: its create
     * replaced them with its own.
     *
     * @return bool whether the material was removed
     */
    public static function discard(System $system, User $user, string $domain): bool
    {
        if (self::isDomainOf($user, $domain)) {
            return false;
        }
        $certDir = $system->projectDirPath((string) $user->username).'/ssl-certs';
        $system->exec(Privileged::files()->removeIfExists(...Domain::certificateMaterial($certDir, $domain)));

        return true;
    }

    /** The name kept, inside its window or past it. */
    private static function keptDomain(User $user): ?string
    {
        $kept = $user->getDetails()[self::DETAIL] ?? null;
        $domain = is_array($kept) ? (string) ($kept['domain'] ?? '') : '';

        return $domain === '' ? null : $domain;
    }

    private static function isDomainOf(User $user, string $domain): bool
    {
        return DomainModel::query()
            ->where('user_id', $user->id)
            ->whereRaw('LOWER(domain) = ?', [strtolower($domain)])
            ->exists();
    }
}
