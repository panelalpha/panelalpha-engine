<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\CheckoutBindVolumes;
use App\Lib\Deploy\Compose\ComposeHarden;
use PHPUnit\Framework\TestCase;

/**
 * A local volume whose `driver_opts` bind `$PWD/<path>` is the checkout bind `./<path>`. repman-io/repman serves
 * nginx's `/nginx/start.sh` that way; with its driver_opts stripped the volume mounted empty and nginx failed
 * `exec: "/nginx/start.sh": stat /nginx/start.sh: no such file or directory`.
 */
final class CheckoutBindVolumesTest extends TestCase
{
    /** repman-io/repman's docker-compose.yml, cut to the volumes that matter. */
    private function repman(): array
    {
        $bind = static fn (string $device): array => [
            'driver' => 'local',
            'driver_opts' => ['type' => 'none', 'device' => $device, 'o' => 'bind'],
        ];

        return [
            'services' => [
                'app' => ['image' => 'buddy/repman:1.3.4', 'volumes' => ['app-var:/app/var', '/app/var/cache', 'app-public:/app/public']],
                'nginx' => [
                    'image' => 'nginx:1.17-alpine',
                    'command' => ['/nginx/start.sh'],
                    'volumes' => ['app-public:/app/public', 'docker-nginx-scripts:/nginx'],
                ],
                'database' => ['image' => 'postgres:17-alpine', 'volumes' => ['postgres-data:/var/lib/postgresql/data']],
            ],
            'volumes' => [
                'postgres-data' => null,
                'app-var' => $bind('$PWD/var'),
                'app-public' => $bind('$PWD/public'),
                'docker-nginx-scripts' => $bind('${PWD}/docker/nginx/scripts'),
            ],
        ];
    }

    public function test_a_pwd_bind_volume_becomes_the_same_bind_on_each_service(): void
    {
        [$compose, $rewritten] = CheckoutBindVolumes::asServiceBinds($this->repman());

        $this->assertSame(['./var:/app/var', '/app/var/cache', './public:/app/public'], $compose['services']['app']['volumes']);
        $this->assertSame(['./public:/app/public', './docker/nginx/scripts:/nginx'], $compose['services']['nginx']['volumes']);
        $this->assertSame(['postgres-data:/var/lib/postgresql/data'], $compose['services']['database']['volumes']);
        $this->assertSame(['postgres-data' => null], $compose['volumes']);
        $this->assertSame([
            'volume app-var: ./var',
            'volume app-public: ./public',
            'volume docker-nginx-scripts: ./docker/nginx/scripts',
        ], $rewritten);
    }

    /** The bind it becomes passes the mount checks every service bind does, and survives them. */
    public function test_the_hardened_run_file_keeps_the_scripts_bind(): void
    {
        $result = ComposeHarden::applyReporting($this->repman(), 4096);

        $this->assertContains('./docker/nginx/scripts:/nginx', $result['compose']['services']['nginx']['volumes']);
        $this->assertArrayNotHasKey('docker-nginx-scripts', $result['compose']['volumes']);
        $this->assertSame([], $result['removed']);
    }

    /** `$PWD/..` is a bind out of the checkout, refused like `../` written on the service. */
    public function test_a_bind_out_of_the_checkout_is_still_refused(): void
    {
        $result = ComposeHarden::applyReporting([
            'services' => ['app' => ['image' => 'alpine', 'volumes' => ['home:/h', 'ok:/ok']]],
            'volumes' => [
                'home' => ['driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '$PWD/../']],
                'ok' => ['driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '$PWD']],
            ],
        ], 4096);

        $this->assertSame(['.:/ok'], $result['compose']['services']['app']['volumes']);
        $this->assertSame(['app: volume ./..:/h'], $result['removed']);
    }

    /** Anything not under `$PWD` keeps what the hardener does to it: an absolute device loses its options. */
    public function test_other_driver_options_are_left_to_the_hardener(): void
    {
        $compose = [
            'services' => ['app' => ['image' => 'alpine', 'volumes' => ['sock:/host-run', 'cache:/cache', 'nfs:/n']]],
            'volumes' => [
                'sock' => ['driver' => 'local', 'driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '/var/run']],
                'cache' => ['driver_opts' => ['type' => 'tmpfs', 'device' => 'tmpfs', 'o' => 'size=100m']],
                'nfs' => ['driver_opts' => ['type' => 'nfs', 'o' => 'nfsvers=4', 'device' => ':$PWD/x']],
                'plugin' => ['driver' => 'rexray', 'driver_opts' => ['o' => 'bind', 'device' => '$PWD/x']],
            ],
        ];

        [$out, $rewritten] = CheckoutBindVolumes::asServiceBinds($compose);

        $this->assertSame($compose, $out);
        $this->assertSame([], $rewritten);
    }

    /** Long syntax becomes a bind; `nocopy`, a volume-only option, goes, and a read-only volume stays read-only. */
    public function test_long_and_short_syntax_keep_their_mode(): void
    {
        [$compose, $rewritten] = CheckoutBindVolumes::asServiceBinds([
            'services' => ['app' => ['image' => 'alpine', 'volumes' => [
                'conf:/etc/app:rw,nocopy',
                'conf:/etc/z:z',
                ['type' => 'volume', 'source' => 'conf', 'target' => '/c', 'read_only' => true, 'volume' => ['nocopy' => true]],
                ['type' => 'bind', 'source' => './conf', 'target' => '/d'],
            ]]],
            'volumes' => ['conf' => ['driver_opts' => ['type' => 'none', 'o' => 'bind,ro', 'device' => '$PWD/config']]],
        ]);

        $this->assertSame([
            './config:/etc/app:ro',
            './config:/etc/z:z,ro',
            ['type' => 'bind', 'source' => './config', 'target' => '/c', 'read_only' => true],
            ['type' => 'bind', 'source' => './conf', 'target' => '/d'],
        ], $compose['services']['app']['volumes']);
        $this->assertArrayNotHasKey('volumes', $compose);
        $this->assertSame(['volume conf: ./config (read-only)'], $rewritten);
    }
}
