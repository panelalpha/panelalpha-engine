<?php

namespace App\Lib\Project;

use App\Models\Domain;
use App\Models\IpSubnet;
use App\Models\Setting;
use App\Models\User;
use App\System;

final class SystemProvisionEnvironment implements ProvisionEnvironment
{
    private ?System $system = null;

    public function usernameRowExists(string $username): bool
    {
        return User::existsByUsername($username);
    }

    public function usernameAvailableOnHost(string $username): bool
    {
        return $this->system()->isUsernameAvailable($username);
    }

    /** @return list<string> */
    public function usernameHolders(string $username): array
    {
        return $this->system()->usernameHolders($username);
    }

    /** @return list<string> */
    public function templates(): array
    {
        $dirs = glob($this->system()->projectFilesTemplateDirPath('*'), GLOB_ONLYDIR) ?: [];

        return array_map(static fn (string $dir): string => basename(dirname($dir)), $dirs);
    }

    public function domainOrAliasExists(string $domain): bool
    {
        return Domain::domainOrAliasExists($domain);
    }

    /** The same search as ProjectIpAddresses::assignFreeDedicatedIpv4/6(), without assigning. */
    public function freeDedicatedIpExists(int $family): bool
    {
        $default = (string) Setting::get($family === 6 ? 'default_ipv6' : 'default_ipv4');
        $reserved = $default === '' ? [] : [$default];
        $subnets = IpSubnet::query()->where('family', $family)->where('is_shared', 0)->get();
        foreach ($subnets as $subnet) {
            if ($subnet->findFreeIp($reserved) !== null) {
                return true;
            }
        }

        return false;
    }

    private function system(): System
    {
        return $this->system ??= new System;
    }
}
