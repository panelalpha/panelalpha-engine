<?php

namespace App\System\Project\Dind\Generation;

use App\System\Services\Webserver;
use Illuminate\Support\Facades\Config;

/**
 * The panel's own front, which names the panel project itself instead of a proxy rule: the catch-all on 80/443 sends
 * every name the host does not serve elsewhere to `APP_LITE_PROXY_CA_HOST:APP_LITE_PROXY_CA_PORT`, and the Admin Area
 * port's vhost to `APP_LITE_PROXY_AA_HOST:APP_LITE_PROXY_AA_PORT`.
 *
 * {@see RouteSwitch} moves proxy rules, so a redeploy that keeps a site served from its second copy left the panel's
 * own address -- an IP, usually, which is this catch-all and no rule at all -- pointing at the container being
 * replaced: 502 on every request for as long as that container takes to answer again. Moving these two ports with the
 * rules keeps the panel served from the copy, and moving them back before the copy goes does the same for the
 * container that replaced it.
 */
final class AppLiteUpstream
{
    /**
     * The config key naming the upstream's host => the one naming its port. Only a port is ever moved: the host is
     * which project the front sends the panel's traffic to, and that does not change during a redeploy.
     */
    private const UPSTREAMS = [
        'env.APP_LITE_PROXY_CA_HOST' => 'env.APP_LITE_PROXY_CA_PORT',
        'env.APP_LITE_PROXY_AA_HOST' => 'env.APP_LITE_PROXY_AA_PORT',
    ];

    public function __construct(
        private readonly Webserver $webserver,
        private readonly string $project,
    ) {}

    /**
     * The port the panel's front sends this project's traffic to; null when the front is off or names another project
     * (the engine's panel is the only one it can name: it is set from the panel's own project name).
     */
    public function port(): ?int
    {
        if (! config('env.APP_LITE_PROXY_ENABLED')) {
            return null;
        }
        foreach (self::UPSTREAMS as $hostKey => $portKey) {
            if ((string) config($hostKey) !== $this->project) {
                continue;
            }
            $port = (int) config($portKey);

            return $port > 0 ? $port : null;
        }

        return null;
    }

    /**
     * Both of the front's upstreams that name this project pointed at $port, rendered and reloaded. False when
     * neither does, or both were already there: nothing to write.
     */
    public function moveTo(int $port): bool
    {
        if ($port < 1) {
            return false;
        }
        $moved = false;
        foreach (self::UPSTREAMS as $hostKey => $portKey) {
            if ((string) config($hostKey) !== $this->project || (int) config($portKey) === $port) {
                continue;
            }
            Config::set($portKey, (string) $port);
            $moved = true;
        }
        if (! $moved) {
            return false;
        }
        // Only a proxy_pass target changed, so no listener moves: a graceful reload applies it.
        $this->webserver->rebuildConfig();
        $this->webserver->reloadRouting();

        return true;
    }
}
