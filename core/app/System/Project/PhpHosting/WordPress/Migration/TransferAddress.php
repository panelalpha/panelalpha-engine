<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use App\Exceptions\ProblemException;
use App\Lib\Http\OutboundUrl;
use App\Models\Ipv4NatMap;
use App\Models\Setting;

/**
 * The engine's IPv4 a source sends the transfer to whatever DNS says: the public address the NAT map gives the default IPv4.
 * A source on the internet cannot reach a private one, so that is refused up front unless EGRESS_ALLOW_PRIVATE allows it.
 */
final class TransferAddress
{
    public const UNREACHABLE = 'engine_address_private';

    /** What PanelAlpha Migrator answers remote-sync with for a private destination its own settings do not allow. */
    public const SOURCE_REFUSED = 'destination_not_allowed';

    /** Null when the engine records none: the source then resolves the name itself. */
    public static function ipv4(): ?string
    {
        $ipv4 = trim((string) Setting::get('default_ipv4'));

        return filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? null : self::publicOf($ipv4);
    }

    private static function publicOf(string $ipv4): string
    {
        $public = Ipv4NatMap::isNatModeEnabled() ? (Ipv4NatMap::getLocalToPublicMap()[$ipv4] ?? null) : null;

        return is_string($public) && filter_var($public, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $public : $ipv4;
    }

    /** Why the source site cannot send the transfer to this engine, or null when it can. */
    public static function refusal(): ?string
    {
        $ipv4 = self::ipv4();
        if ($ipv4 === null || self::reachable($ipv4)) {
            return null;
        }

        return "This engine's IPv4 address {$ipv4} is not a public address, so the source site cannot send the "
            ."transfer to it. Set the engine's public IPv4 address as its default IPv4, or map the default IPv4 to it "
            .'in the IPv4 NAT map, before importing. When the source site is on the same private network, allow '
            ."private addresses with EGRESS_ALLOW_PRIVATE and also list {$ipv4} in allowed_destinations in "
            .'wp-content/'.MigratorDestinationConfig::SETUP_FILE.' on the source, as its PanelAlpha Migrator sends to '
            .'no private address otherwise. '.self::setupFileNote($ipv4);
    }

    /**
     * Why the source's plugin refused the destination: EGRESS_ALLOW_PRIVATE lifts only this engine's checks, and the
     * plugin's own guard refuses a private address. Names which side refused and what lifts it.
     */
    public static function refusedBySource(): string
    {
        $ipv4 = self::ipv4();
        $address = $ipv4 ?? "the address this engine's domain resolves to";
        $listed = $ipv4 ?? 'that address';

        return "The source site's PanelAlpha Migrator refused to send the transfer to {$address}: it sends to no "
            .'loopback or private address that its own allowed_destinations does not list, and EGRESS_ALLOW_PRIVATE '
            ."lifts only this engine's checks. Add {$listed} to allowed_destinations in wp-content/"
            .MigratorDestinationConfig::SETUP_FILE.' on the source site, or set this engine\'s public IPv4 address as '
            .'its default IPv4 (or map the default IPv4 to it in the IPv4 NAT map), then resume the import. '
            .self::setupFileNote($ipv4);
    }

    /**
     * The plugin reads the setup file once and deletes it, and the import removes the plugin together with the list
     * it kept, so a list written for one import is gone by the next.
     */
    private static function setupFileNote(?string $ipv4): string
    {
        $example = var_export($ipv4 ?? '203.0.113.10', true);

        return 'The plugin reads that file once and deletes it, and forgets the list when the import removes the '
            .'plugin, so write the file again before every import or resume from that source, for example: '
            ."<?php return ['allowed_destinations' => [{$example}]];";
    }

    /**
     * @throws ProblemException 409 when the source site cannot reach this engine
     */
    public static function assertReachable(): void
    {
        $refusal = self::refusal();
        if ($refusal !== null) {
            throw ProblemException::conflict('url', self::UNREACHABLE, $refusal);
        }
    }

    private static function reachable(string $ipv4): bool
    {
        $flags = OutboundUrl::allowsPrivate() ? FILTER_FLAG_NO_RES_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;

        return filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | $flags) !== false;
    }
}
