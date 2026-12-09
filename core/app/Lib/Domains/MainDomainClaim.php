<?php

namespace App\Lib\Domains;

use App\Exceptions\ProjectBusyException;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The project's name moved from the one the request read to the new one in a single conditional write, so of two
 * changes of the main domain made at once only the first goes through and the other changes nothing.
 */
final class MainDomainClaim
{
    /**
     * @throws ProjectBusyException when the main domain changed since $user was read
     * @throws UniqueConstraintViolationException when another project holds $name
     */
    public static function take(User $user, string $name): void
    {
        $read = $user->getOriginal('domain');
        $query = User::query()->whereKey($user->getKey());
        $read === null ? $query->whereNull('domain') : $query->where('domain', $read);
        if ($query->update(['domain' => $name]) === 0) {
            throw ProjectBusyException::mainDomainChanged((string) $user->username);
        }
    }
}
