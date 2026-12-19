<?php

namespace App\Lib\Ip;

use App\Models\IpAssigned;
use App\Models\IpSubnet;
use App\System;
use Illuminate\Support\Facades\Log;

/**
 * Puts an assigned address on the host interface. Sites rebuilt onto an address the host lacks would be dead, so the
 * interface is read back and the assignment rolled back when the address is not there. An address this call added is
 * taken off again; one whose add failed may belong to someone else, and is recorded as not added by the engine.
 */
class HostIpAddress
{
    public function __construct(private readonly System $system) {}

    /** @throws HostIpAddressNotAdded once the row is rolled back */
    public function addOrRollBack(IpAssigned $ip, IpSubnet $subnet): void
    {
        $address = $ip->ip_address;
        $added = false;
        try {
            $network = $this->system->network();
            $cmd = $network->generateIpAddressAddCommand($address, $subnet->mask, $subnet->family);
            $added = $this->system->runProcessOnHost($cmd)->isSuccessful();
            $applied = $network->interfaceHasAddress($address, $subnet->mask, $subnet->family);
        } catch (\Exception $e) {
            $this->rollBack($ip, $subnet, $added);

            Log::warning("Could not add IP address {$address} to network interface", [
                'exception_message' => $e->getMessage(),
            ]);

            throw new HostIpAddressNotAdded("Could not add IP address {$address} to the host network interface: {$e->getMessage()}", 0, $e);
        }

        if (! $applied) {
            $this->rollBack($ip, $subnet, true);

            throw new HostIpAddressNotAdded("The host network interface does not carry {$address}/{$subnet->mask} after adding it, "
                .'so the assignment was rolled back.');
        }
        $this->recordAddedToHost($ip, $added || self::addedForAnotherHolder($ip));
    }

    /** An address the host carried before the engine added it stays on the host when its project is deleted. */
    private function recordAddedToHost(IpAssigned $ip, bool $added): void
    {
        $ip->added_to_host = $added;
        IpAssigned::query()->whereKey($ip->getKey())->update(['added_to_host' => $added]);
    }

    /** A shared address the engine added for another project is on the host because of the engine too. */
    private static function addedForAnotherHolder(IpAssigned $ip): bool
    {
        return IpAssigned::query()
            ->where('ip_address', $ip->ip_address)
            ->whereKeyNot($ip->getKey())
            ->where('added_to_host', true)
            ->exists();
    }

    private function rollBack(IpAssigned $ip, IpSubnet $subnet, bool $takeOff): void
    {
        try {
            $ip->delete();
        } catch (\Throwable $e) {
            Log::warning("Could not roll back IP assignment {$ip->ip_address}", [
                'exception_message' => $e->getMessage(),
            ]);
        }
        if ($takeOff) {
            app(HostIpCleanup::class)->removeUnusedAddress($ip, $subnet);
        }
    }
}
