<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Dind\TenantNetwork;
use App\System\Project\Dind as DindProject;
use App\System\Services\Pgsql;

/**
 * The `extra_hosts` entry that lets an application reach sites-pgsql by name,
 * for the reason {@see AppDatabase::extraHosts()} gives for sites-db: the
 * account's nested Docker resolves none of the engine's names, but can route
 * to the address the tenant network pins.
 */
final class PgsqlHostPin
{
    /**
     * @return list<string> a compose `extra_hosts` list, empty when the name
     *                      resolves to nothing worth pinning
     */
    public static function extraHosts(?DindProject $account = null): array
    {
        $host = Pgsql::hostname();
        $address = ($account !== null && $host === Pgsql::FALLBACK_HOST ? self::tenantNetworkAddress($account) : null)
            ?? gethostbyname($host);

        return $address === $host || filter_var($address, FILTER_VALIDATE_IP) === false
            ? []
            : ["{$host}:{$address}"];
    }

    private static function tenantNetworkAddress(DindProject $account): ?string
    {
        try {
            return TenantNetwork::sitesPgsqlAddressFor(
                $account->system()->exec(TenantNetwork::accountNetworksArgv($account->username()), [], 30)
            );
        } catch (\Throwable) {
            return null;
        }
    }
}
