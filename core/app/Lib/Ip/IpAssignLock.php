<?php

namespace App\Lib\Ip;

use Illuminate\Support\Facades\Cache;

/**
 * Serialises what decides who holds an address: an assign's check and insert, and a project delete's read of its rows
 * and removal of its user row. A delete that read its rows before a parallel assign inserted one would otherwise leave
 * that address on the host with nothing to take it off.
 */
final class IpAssignLock
{
    private const NAME = 'ip-assign';

    private const SECONDS = 10;

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        return Cache::lock(self::NAME, self::SECONDS)->block(self::SECONDS, $callback);
    }
}
