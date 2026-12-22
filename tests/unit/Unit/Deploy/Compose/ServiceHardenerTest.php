<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\LinkedSource;
use App\Lib\Deploy\Compose\ServiceHardener;
use App\Lib\Host\HostCpus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\TestNetwork;

/**
 * What a service from someone else's compose file is allowed to ask for. The stripped keys reach past the
 * Docker-in-Docker account: a mounted Docker socket is root on the account's daemon, `privileged` and `pid: host` are
 * the standard container escapes, and `network_mode: host` joins the account's network namespace. The memory and pid
 * limits keep a fork bomb from taking the host down.
 */
class ServiceHardenerTest extends TestCase
{
    /** CPU settings below are held to the host's count; a fixed one keeps them independent of the machine running this. */
    protected function setUp(): void
    {
        parent::setUp();
        HostCpus::fake(64);
    }

    protected function tearDown(): void
    {
        HostCpus::fake(null);
        parent::tearDown();
    }

    public function test_the_container_escapes_are_stripped(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app',
            'privileged' => true,
            'pid' => 'host',
            'ipc' => 'host',
            'uts' => 'host',
            'devices' => ['/dev/kvm:/dev/kvm'],
        ]);

        foreach (['privileged', 'pid', 'ipc', 'uts', 'devices'] as $key) {
            $this->assertArrayNotHasKey($key, $service, $key);
        }
    }

    public function test_the_keys_that_opt_out_of_the_accounts_limits_are_stripped(): void
    {
        $service = ServiceHardener::withoutEscapes([
            'image' => 'acme/app',
            'cgroupns_mode' => 'host',
            'runtime' => 'runc',
            'oom_kill_disable' => true,
            'oom_score_adj' => -1000,
            'storage_opt' => ['size' => '20G'],
            'use_api_socket' => true,
        ]);

        $this->assertSame(['image' => 'acme/app'], $service);
    }

    public function test_a_lifecycle_hook_runs_without_the_privileges_it_asks_for(): void
    {
        $service = [
            'image' => 'acme/app',
            'post_start' => [
                ['command' => './warm.sh', 'user' => 'root', 'privileged' => true],
                ['command' => './ready.sh', 'privileged' => false],
            ],
            'pre_stop' => [['command' => './drain.sh', 'privileged' => '${ASK:-true}']],
        ];

        $this->assertSame(['post_start: privileged', 'pre_stop: privileged'], ServiceHardener::escapesIn($service));
        $clean = ServiceHardener::withoutEscapes($service);
        $this->assertSame([
            ['command' => './warm.sh', 'user' => 'root'],
            ['command' => './ready.sh', 'privileged' => false],
        ], $clean['post_start']);
        $this->assertSame([['command' => './drain.sh']], $clean['pre_stop']);
        $this->assertSame([], ServiceHardener::escapesIn($clean));
    }

    /** `gpus:` asks the daemon for the host's GPUs or CDI devices, like `devices:`; a merge key hid it no better. */
    public function test_a_request_for_the_hosts_gpus_is_stripped(): void
    {
        $compose = Yaml::parse(<<<'YAML'
        x-gpu: &gpu
          gpus: all
        services:
          web:
            image: acme/app
            gpus: [{driver: nvidia, count: all}]
          worker:
            <<: *gpu
            image: acme/worker
        YAML);

        $this->assertSame(['image' => 'acme/app'], ServiceHardener::withoutEscapes($compose['services']['web']));
        $this->assertSame(['image' => 'acme/worker'], ServiceHardener::withoutEscapes($compose['services']['worker']));
        $this->assertArrayNotHasKey('gpus', ServiceHardener::harden('web', $compose['services']['web']));
    }

    public function test_binds_of_the_account_containers_own_filesystem_are_removed(): void
    {
        $service = ServiceHardener::withoutEscapes([
            'image' => 'acme/app',
            'volumes' => [
                '/home/acct/docker:/d',
                '/root:/r',
                '/usr/bin:/b',
                '/opt:/o',
                '/var/spool/cron:/c',
                '/run/service:/s',
                '~/docker:/d2',
                '${HOME}:/h',
                '../../../etc:/e',
                '../docker/volumes:/v',
                ['type' => 'bind', 'source' => '../../..', 'target' => '/all'],
                './data:/data',
                '.cache:/cache',
                '../.panelalpha/app/config.json:/config.json',
                '../:/account',
                'named:/named',
                '/srv/data:/srv',
                '/tmp:/t',
                '/mnt/media:/m',
            ],
        ]);

        $this->assertSame([
            './data:/data',
            '.cache:/cache',
            '../.panelalpha/app/config.json:/config.json',
            'named:/named',
        ], $service['volumes']);
    }

    /**
     * Bind sources are an allowlist: an absolute path is kept only in the
     * checkout or ~/.panelalpha. A list of what to refuse kept missing one
     * (/tmp, /srv, /mnt all passed).
     */
    public function test_an_absolute_bind_is_kept_only_inside_the_checkout_or_panelalpha(): void
    {
        $volumes = [
            '/home/acct/project:/app',
            '/home/acct/project/data:/data',
            ['type' => 'bind', 'source' => '/home/acct/project/./uploads', 'target' => '/u'],
            '/home/acct/.panelalpha/state:/state',
            '/home/acct/projects:/near-miss',
            '/home/acct/project/../docker:/d',
            '/tmp:/t',
            '/srv/data:/s',
            '/mnt:/m',
            '/media/usb:/media',
            '/data:/data2',
            './rel:/rel',
        ];
        $service = ServiceHardener::withoutEscapes(['volumes' => $volumes], [], 'acct', '/nonexistent-core-view/acct/project');

        $this->assertSame([
            '/home/acct/project:/app',
            '/home/acct/project/data:/data',
            ['type' => 'bind', 'source' => '/home/acct/project/./uploads', 'target' => '/u'],
            '/home/acct/.panelalpha/state:/state',
            './rel:/rel',
        ], $service['volumes']);
        $this->assertSame(
            ['/home/acct/projects:/near-miss', '/home/acct/project/../docker:/d', '/tmp:/t', '/srv/data:/s', '/mnt:/m', '/media/usb:/media', '/data:/data2'],
            ServiceHardener::forbiddenMounts(['volumes' => $volumes], [], 'acct', '/nonexistent-core-view/acct/project')
        );
    }

    public function test_only_the_accounts_own_panelalpha_tree_is_bound_by_absolute_path(): void
    {
        $service = ServiceHardener::withoutEscapes([
            'image' => 'acme/app',
            'volumes' => [
                '/home/acct/.panelalpha:/state',
                '/home/acct/.panelalpha/trac:/data',
                ['type' => 'bind', 'source' => '/home/acct//.panelalpha/./conduit/data', 'target' => '/c'],
                '/home/acct/.panelalpha/../docker:/d',
                '/home/acct/.panelalpha/x/../../project:/p',
                '/home/acct/.panelalphax:/x',
                '/home/acct/project:/project',
                '/home/acct:/home',
                '/home/other/.panelalpha:/other',
                '/home/.panelalpha:/h',
                '/home:/all',
                '/root/.panelalpha/trac:/r',
                '/tmp/../home/acct/.panelalpha/ok:/ok',
                '/tmp/../etc:/e',
            ],
        ], accountUser: 'acct');

        $this->assertSame([
            '/home/acct/.panelalpha:/state',
            '/home/acct/.panelalpha/trac:/data',
            ['type' => 'bind', 'source' => '/home/acct//.panelalpha/./conduit/data', 'target' => '/c'],
            '/tmp/../home/acct/.panelalpha/ok:/ok',
        ], $service['volumes']);

        // Without an account nothing under /home is allowed.
        $this->assertArrayNotHasKey(
            'volumes',
            ServiceHardener::withoutEscapes(['volumes' => ['/home/acct/.panelalpha/trac:/data']])
        );
    }

    /**
     * A relative `../.panelalpha/...` source is kept even when the engine's own
     * process cannot read into ~/.panelalpha to rule out a symlink (private,
     * 0700, same as a real account): root is asked instead, and says none is one.
     */
    public function test_a_relative_panelalpha_bind_is_kept_even_when_panelalpha_is_unreadable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root searches every directory');
        }
        $root = sys_get_temp_dir() . '/service-hardener-' . bin2hex(random_bytes(4));
        $home = $root . '/acct';
        mkdir($home . '/project', 0755, true);
        // 0000, not the real 0700: this single process owns whatever it creates,
        // so 0700 would still let it search the directory. 0000 is how
        // LinkedSourceTest reproduces "the caller cannot search this" too.
        mkdir($home . '/.panelalpha', 0000, true);
        LinkedSource::checkLinksAsRootWith(static fn (string $path): bool => false);
        try {
            $service = ServiceHardener::withoutEscapes([
                'image' => 'acme/app',
                'volumes' => [
                    '../.panelalpha/app/config.json:/config.json',
                    '../.panelalpha:/state',
                ],
            ], accountUser: 'acct', projectDir: $home . '/project');

            $this->assertSame([
                '../.panelalpha/app/config.json:/config.json',
                '../.panelalpha:/state',
            ], $service['volumes']);
        } finally {
            LinkedSource::checkLinksAsRootWith(null);
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /**
     * The absolute form too, as recipe hooks write it into .env and an
     * override interpolates it (`${CRAFTY_DATA}/config:/...`).
     */
    public function test_an_absolute_panelalpha_bind_is_kept_even_when_panelalpha_is_unreadable(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root searches every directory');
        }
        $root = sys_get_temp_dir() . '/service-hardener-' . bin2hex(random_bytes(4));
        $home = $root . '/acct';
        mkdir($home . '/project', 0755, true);
        mkdir($home . '/.panelalpha', 0000, true);
        LinkedSource::checkLinksAsRootWith(static fn (string $path): bool => false);
        try {
            $service = ServiceHardener::withoutEscapes([
                'image' => 'acme/app',
                'volumes' => [
                    '/home/acct/.panelalpha/trac:/data',
                    '${CRAFTY_DATA}/config:/crafty/app/config',
                    '/home/acct/.panelalpha/../docker:/d',
                ],
            ], ['CRAFTY_DATA' => '/home/acct/.panelalpha/crafty'], accountUser: 'acct', projectDir: $home . '/project');

            $this->assertSame([
                '/home/acct/.panelalpha/trac:/data',
                '${CRAFTY_DATA}/config:/crafty/app/config',
            ], $service['volumes']);
        } finally {
            LinkedSource::checkLinksAsRootWith(null);
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function test_a_capability_beyond_the_default_set_is_stripped(): void
    {
        foreach ([['ALL'], ['SYS_ADMIN', 'SYS_PTRACE', 'SYS_MODULE'], 'ALL', []] as $caps) {
            $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'cap_add' => $caps]);

            $this->assertArrayNotHasKey('cap_add', $service, json_encode($caps));
        }
    }

    public function test_a_careful_privilege_drop_keeps_the_capabilities_it_adds_back(): void
    {
        // Drop everything, add back just enough to chown a data dir and switch
        // to a non-root user. Stripping cap_add left the entrypoint with none.
        $caps = ['CHOWN', 'SETUID', 'SETGID', 'DAC_OVERRIDE', 'FOWNER'];
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app',
            'cap_drop' => ['ALL'],
            'cap_add' => $caps,
        ]);

        $this->assertSame(['ALL'], $service['cap_drop']);
        $this->assertSame($caps, $service['cap_add']);
    }

    public function test_a_mixed_capability_list_keeps_only_the_default_ones(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app',
            'cap_add' => ['ALL', 'CAP_CHOWN', 'sys_admin', 'setuid', ' NET_BIND_SERVICE ', 'cap_net_admin', 42],
        ]);

        $this->assertSame(['CAP_CHOWN', 'setuid', 'NET_BIND_SERVICE', 'cap_net_admin'], $service['cap_add']);
    }

    public function test_net_admin_is_kept_for_binaries_that_carry_it_as_a_file_capability(): void
    {
        // NetAlertX: python3 has cap_net_admin+eip, and without it in the
        // bounding set execve fails with EPERM before any network work.
        $service = ServiceHardener::harden('netalertx', [
            'image' => 'ghcr.io/netalertx/netalertx:26.9.0',
            'cap_drop' => ['ALL'],
            'cap_add' => ['NET_ADMIN', 'NET_RAW', 'NET_BIND_SERVICE', 'CHOWN', 'SETUID', 'SETGID'],
        ]);

        $this->assertSame(
            ['NET_ADMIN', 'NET_RAW', 'NET_BIND_SERVICE', 'CHOWN', 'SETUID', 'SETGID'],
            $service['cap_add']
        );
    }

    /**
     * jawanndenn's postgres drops everything and adds DAC_READ_SEARCH back; without it the entrypoint's
     * `find /var/lib/postgresql/data` is denied and the database restarts forever.
     */
    public function test_dac_read_search_is_replaced_by_dac_override(): void
    {
        $service = ServiceHardener::harden('postgres', [
            'image' => 'postgres:17.5-alpine3.21',
            'cap_drop' => ['ALL'],
            'cap_add' => ['CHOWN', 'DAC_READ_SEARCH', 'FOWNER', 'SETGID', 'SETUID'],
        ]);

        $this->assertSame(['CHOWN', 'DAC_OVERRIDE', 'FOWNER', 'SETGID', 'SETUID'], $service['cap_add']);
        // Asked for both, it is listed once.
        $both = ServiceHardener::harden('db', ['image' => 'postgres', 'cap_add' => ['CAP_DAC_OVERRIDE', 'CAP_DAC_READ_SEARCH']]);
        $this->assertSame(['CAP_DAC_OVERRIDE'], $both['cap_add']);
    }

    public function test_a_single_capability_written_as_a_string_is_kept_as_a_list(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'cap_add' => 'NET_BIND_SERVICE']);

        $this->assertSame(['NET_BIND_SERVICE'], $service['cap_add']);
    }

    public function test_a_memlock_ulimit_an_account_cannot_grant_is_removed(): void
    {
        // Elasticsearch's documented setting; runc fails with "error setting
        // rlimit type 8" because the account's own limit is 8 MB.
        $service = ServiceHardener::harden('es', [
            'image' => 'elasticsearch:8.19.0',
            'ulimits' => ['memlock' => ['soft' => -1, 'hard' => -1], 'nofile' => 65536],
        ]);
        $this->assertSame(['nofile' => 65536], $service['ulimits']);

        $service = ServiceHardener::harden('es', ['image' => 'opensearch', 'ulimits' => ['memlock' => -1]]);
        $this->assertArrayNotHasKey('ulimits', $service);
    }

    public function test_a_nofile_ulimit_above_the_accounts_own_is_lowered_to_it(): void
    {
        // runc: "error setting rlimit type 7: operation not permitted" above 524288.
        $service = ServiceHardener::harden('db', [
            'image' => 'acme/db',
            'ulimits' => ['nofile' => ['soft' => 65536, 'hard' => 1048576], 'nproc' => 65535],
        ]);
        $this->assertSame(['nofile' => ['soft' => 65536, 'hard' => 524288], 'nproc' => 65535], $service['ulimits']);

        $this->assertSame(['nofile' => 524288], ServiceHardener::harden('a', ['image' => 'x', 'ulimits' => ['nofile' => -1]])['ulimits']);
        $this->assertSame(['nofile' => 65536], ServiceHardener::harden('a', ['image' => 'x', 'ulimits' => ['nofile' => 65536]])['ulimits']);
    }

    /** /bin is a symlink to usr/bin in the account; Docker follows it, so /usr alone was walked around. */
    public function test_usr_merged_symlinks_are_refused_like_usr(): void
    {
        $service = ServiceHardener::withoutEscapes([
            'image' => 'acme/app',
            'volumes' => ['/bin:/hb', '/sbin/:/s', '/lib:/l', '/lib64:/l64', ['type' => 'bind', 'source' => '/lib32', 'target' => '/l32'], 'binaries:/ok'],
        ]);

        $this->assertSame(['binaries:/ok'], $service['volumes']);
    }

    public function test_every_service_may_ping_as_a_non_root_user(): void
    {
        // The account's daemon runs in a user namespace and skips Docker's
        // default ping_group_range, so `ping` as nagios failed.
        $service = ServiceHardener::harden('nagios', ['image' => 'manios/nagios:4.5.14']);

        $this->assertSame(['net.ipv4.ping_group_range' => '0 65535'], $service['sysctls']);
    }

    public function test_a_healthcheck_url_on_localhost_asks_the_ipv4_loopback(): void
    {
        $service = ServiceHardener::harden('meilisearch', [
            'image' => 'getmeili/meilisearch:latest',
            'healthcheck' => ['test' => ['CMD', 'wget', '--no-verbose', '--spider', 'http://localhost:7700/health']],
        ]);
        $shell = ServiceHardener::harden('web', [
            'image' => 'nginx:1.27',
            'healthcheck' => ['test' => 'curl -f http://localhost/ || exit 1'],
        ]);

        $loopback = TestNetwork::LOOPBACK;
        $this->assertSame(['CMD', 'wget', '--no-verbose', '--spider', "http://{$loopback}:7700/health"], $service['healthcheck']['test']);
        $this->assertSame("curl -f http://{$loopback}/ || exit 1", $shell['healthcheck']['test']);
    }

    public function test_a_healthcheck_naming_localhost_outside_a_url_is_left_as_written(): void
    {
        // Not a MySQL ping: that one is moved to TCP on purpose, because MySQL's `localhost` means the socket.
        $test = ['CMD', 'redis-cli', '-h', 'localhost', 'ping'];
        $service = ServiceHardener::harden('cache', ['image' => 'redis:7.4', 'healthcheck' => ['test' => $test]]);
        $domain = ServiceHardener::harden('web', [
            'image' => 'nginx:1.27',
            'healthcheck' => ['test' => 'wget -qO- http://localhost.localdomain/'],
        ]);

        $this->assertSame($test, $service['healthcheck']['test']);
        $this->assertSame('wget -qO- http://localhost.localdomain/', $domain['healthcheck']['test']);
    }

    public function test_only_network_namespaced_sysctls_survive_in_either_form(): void
    {
        $map = ServiceHardener::withoutEscapes(['sysctls' => [
            'kernel.shm_rmid_forced' => 1,
            'vm.overcommit_memory' => 1,
            'net.ipv4.ip_unprivileged_port_start' => 80,
        ]]);
        $list = ServiceHardener::withoutEscapes(['sysctls' => [
            'kernel.domainname=x',
            'net.ipv4.ping_group_range=0 1000',
        ]]);

        $this->assertSame(['net.ipv4.ip_unprivileged_port_start' => 80], $map['sysctls']);
        $this->assertSame(['net.ipv4.ping_group_range=0 1000'], $list['sysctls']);
        $this->assertArrayNotHasKey('sysctls', ServiceHardener::withoutEscapes(['sysctls' => ['kernel.msgmax' => 1]]));
    }

    public function test_the_ping_range_is_added_beside_the_services_own_sysctls_and_never_over_them(): void
    {
        $list = ServiceHardener::harden('app', ['image' => 'a', 'sysctls' => ['net.ipv4.ip_unprivileged_port_start=0']]);
        $own = ServiceHardener::harden('app', ['image' => 'a', 'sysctls' => ['net.ipv4.ping_group_range' => '1000 1000']]);
        $shared = ServiceHardener::harden('app', ['image' => 'a', 'network_mode' => 'service:vpn']);

        $this->assertSame(
            ['net.ipv4.ip_unprivileged_port_start=0', 'net.ipv4.ping_group_range=0 65535'],
            $list['sysctls']
        );
        $this->assertSame(['net.ipv4.ping_group_range' => '1000 1000'], $own['sysctls']);
        $this->assertArrayNotHasKey('sysctls', $shared);
    }

    public function test_host_networking_is_stripped(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'network_mode' => 'host']);

        $this->assertArrayNotHasKey('network_mode', $service);
    }

    /** Hypermind ran on host networking with PORT=3000 and published nothing. */
    public function test_a_host_networked_service_publishes_its_port_env(): void
    {
        $service = ServiceHardener::harden('hypermind', [
            'image' => 'ghcr.io/lklynet/hypermind:latest',
            'network_mode' => 'host',
            'environment' => ['PORT=3000'],
        ]);

        $this->assertArrayNotHasKey('network_mode', $service);
        $this->assertSame(['3000:3000'], $service['ports']);

        $mapForm = ServiceHardener::harden('app', ['image' => 'a', 'network_mode' => 'host', 'environment' => ['PORT' => 8080]]);
        $this->assertSame(['8080:8080'], $mapForm['ports']);
    }

    public function test_a_host_networked_service_that_already_publishes_is_left_alone(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app', 'network_mode' => 'host', 'ports' => ['8000:8000'], 'environment' => ['PORT=3000'],
        ]);
        $this->assertSame(['8000:8000'], $service['ports']);

        $noPort = ServiceHardener::harden('app', ['image' => 'acme/app', 'network_mode' => 'host']);
        $this->assertArrayNotHasKey('ports', $noPort);
    }

    public function test_another_network_mode_is_left_alone(): void
    {
        // `service:db` and `none` are legitimate and confer nothing.
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'network_mode' => 'none']);

        $this->assertSame('none', $service['network_mode']);
    }

    public function test_a_mounted_docker_socket_is_removed(): void
    {
        // Root on the account's daemon, which is the whole isolation boundary.
        foreach ([
            '/var/run/docker.sock:/var/run/docker.sock',
            '/var/run/docker.sock:/var/run/docker.sock:ro',
            '/run/docker.sock:/run/docker.sock',
            './docker.sock:/var/run/docker.sock',
            '/var/run/docker.sock',
        ] as $mount) {
            $service = ServiceHardener::harden('app', [
                'image' => 'acme/app',
                'volumes' => [$mount, 'data:/data'],
            ]);

            $this->assertSame(['data:/data'], $service['volumes'], $mount);
        }
    }

    public function test_a_long_form_socket_mount_is_removed(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app',
            'volumes' => [
                ['type' => 'bind', 'source' => '/var/run/docker.sock', 'target' => '/var/run/docker.sock'],
                ['type' => 'volume', 'source' => 'data', 'target' => '/data'],
            ],
        ]);

        $this->assertCount(1, $service['volumes']);
        $this->assertSame('data', $service['volumes'][0]['source']);
    }

    public function test_an_ordinary_mount_that_merely_mentions_a_socket_survives(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app',
            'volumes' => ['sockets:/app/sockets', './my-docker.sock.bak:/backup/docker.sock.bak'],
        ]);

        $this->assertCount(2, $service['volumes']);
    }

    /** The account container's boot scripts and runtime sockets are not the app's to mount. */
    public function test_binds_of_the_account_containers_boot_and_run_paths_are_removed(): void
    {
        foreach ([
            '/entrypoint.d:/x',
            '/entrypoint.sh:/x',
            '/run/service:/s',
            '/run/containerd:/c',
            '/var/run/service:/s',
        ] as $mount) {
            $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'volumes' => [$mount, 'data:/data']]);
            $this->assertSame(['data:/data'], $service['volumes'], $mount);
        }
        $long = ServiceHardener::withoutEscapes(['volumes' => [['type' => 'bind', 'source' => '/entrypoint.d', 'target' => '/e']]]);
        $this->assertArrayNotHasKey('volumes', $long);
    }

    /**
     * A named volume of the local driver mounts whatever `device:` says, and
     * the service only names the volume.
     */
    public function test_top_level_volumes_lose_driver_options_that_mount_a_path(): void
    {
        [$compose, $removed] = ServiceHardener::withoutVolumeDriverOptions([
            'services' => ['app' => ['image' => 'alpine', 'volumes' => ['sock:/host-run', 'cache:/cache', 'data:/data']]],
            'volumes' => [
                'sock' => ['driver' => 'local', 'driver_opts' => ['type' => 'none', 'o' => 'bind', 'device' => '/var/run']],
                'lower' => ['driver_opts' => ['type' => 'overlay', 'o' => 'lowerdir=/etc,upperdir=/u,workdir=/w', 'device' => 'overlay']],
                'sneaky' => ['driver_opts' => ['type' => 'tmpfs', 'o' => 'bind', 'device' => '/']],
                'cache' => ['driver_opts' => ['type' => 'tmpfs', 'device' => 'tmpfs', 'o' => 'size=100m']],
                'data' => null,
                'plain' => ['labels' => ['a' => 'b']],
            ],
        ]);

        $this->assertSame(['driver' => 'local'], $compose['volumes']['sock']);
        $this->assertSame([], $compose['volumes']['lower']);
        $this->assertSame([], $compose['volumes']['sneaky']);
        $this->assertSame(['type' => 'tmpfs', 'device' => 'tmpfs', 'o' => 'size=100m'], $compose['volumes']['cache']['driver_opts']);
        $this->assertNull($compose['volumes']['data']);
        $this->assertSame(['labels' => ['a' => 'b']], $compose['volumes']['plain']);
        $this->assertSame(['volume sock: driver_opts', 'volume lower: driver_opts', 'volume sneaky: driver_opts'], $removed);
    }

    public function test_a_volume_whose_driver_options_interpolate_to_a_bind_loses_them(): void
    {
        [$compose, $removed] = ServiceHardener::withoutVolumeDriverOptions([
            'volumes' => [
                'defaulted' => ['driver_opts' => ['type' => 'tmpfs', 'o' => '${PAYLOAD_OPTS:-rbind}', 'device' => '/']],
                'fromEnv' => ['driver_opts' => ['type' => 'tmpfs', 'o' => '${MOUNT_OPTS}', 'device' => '/']],
                'typed' => ['driver_opts' => ['type' => '${KIND:-tmpfs}', 'o' => 'size=10m', 'device' => '/']],
                'unknowable' => ['driver_opts' => ['type' => 'tmpfs', 'o' => '${HOME}', 'device' => '/']],
                'sized' => ['driver_opts' => ['type' => 'tmpfs', 'o' => 'size=${SIZE:-100m}', 'device' => 'tmpfs']],
            ],
        ], ['MOUNT_OPTS' => ['size=1m', 'bind'], 'KIND' => ['none']]);

        $this->assertSame([], $compose['volumes']['defaulted']);
        $this->assertSame([], $compose['volumes']['fromEnv']);
        $this->assertSame([], $compose['volumes']['typed']);
        $this->assertSame([], $compose['volumes']['unknowable']);
        $this->assertSame(['type' => 'tmpfs', 'o' => 'size=${SIZE:-100m}', 'device' => 'tmpfs'], $compose['volumes']['sized']['driver_opts']);
        $this->assertSame(['volume defaulted: driver_opts', 'volume fromEnv: driver_opts', 'volume typed: driver_opts', 'volume unknowable: driver_opts'], $removed);
    }

    /** Compose bind-mounts a file-backed secret or config into the service. */
    public function test_secrets_and_configs_from_a_forbidden_file_are_removed(): void
    {
        [$compose, $removed] = ServiceHardener::withoutUnsafeFileSources([
            'services' => ['app' => ['image' => 'alpine', 'secrets' => ['s', 'ok']]],
            'secrets' => [
                's' => ['file' => '/var/run/docker.sock'],
                'ok' => ['file' => './secrets/db_password.txt'],
                'env' => ['environment' => 'DB_PASSWORD'],
            ],
            'configs' => ['c' => ['file' => '/etc/shadow'], 'nginx' => ['file' => './nginx.conf']],
        ]);

        $this->assertSame(['ok', 'env'], array_keys($compose['secrets']));
        $this->assertSame(['nginx'], array_keys($compose['configs']));
        $this->assertSame(['secret s: file /var/run/docker.sock', 'config c: file /etc/shadow'], $removed);
    }

    public function test_the_kept_volumes_are_reindexed(): void
    {
        // A gap serialises as a YAML map where compose wants a sequence.
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/app',
            'volumes' => ['/var/run/docker.sock:/var/run/docker.sock', 'data:/data'],
        ]);

        $this->assertSame([0], array_keys($service['volumes']));
    }

    public function test_a_mount_source_is_checked_as_compose_interpolates_it(): void
    {
        // Compose substitutes the default when NOPE is unset, and X from .env.
        $env = ['X' => ['/var/run'], 'DOCS' => ['/etc'], 'DATA_DIR' => ['./storage']];
        foreach ([
            '${NOPE:-/var/run}:/x',
            '${X}:/y',
            '$X/docker.sock:/sock',
            '${SOCK:-/var/run/docker.sock}:/docker.sock',
            '${DOCS}/nginx:/conf:ro',
            '${ROOT:-/}:/hostfs',
            '${A:-${B:-/proc}}:/p',
            '${HOME}/.ssh:/ssh',
            '${BROKEN:-/data:/data',
        ] as $mount) {
            $service = ServiceHardener::withoutEscapes(['volumes' => [$mount, 'data:/data']], $env);

            $this->assertSame(['data:/data'], $service['volumes'], $mount);
        }

        $long = ServiceHardener::withoutEscapes(['volumes' => [
            ['type' => 'bind', 'source' => '${X}', 'target' => '/x'],
            ['type' => 'bind', 'source' => '${DATA_DIR:-./data}', 'target' => '/data'],
        ]], $env);
        $this->assertSame(['${DATA_DIR:-./data}'], array_column($long['volumes'], 'source'));
    }

    /** A lone field is a container path, not a source; one that interpolates may still become `source:target`. */
    public function test_a_lone_field_is_an_anonymous_volume_unless_it_interpolates_to_a_bind(): void
    {
        $kept = ServiceHardener::withoutEscapes(['volumes' => ['/var/lib/mysql', '/anon/']], [], 'acct', '/nonexistent-core-view/acct/project');
        $this->assertSame(['/var/lib/mysql', '/anon/'], $kept['volumes']);

        $env = ['MOUNT' => ['/etc:/host-etc']];
        foreach (['${MOUNT}', '/var/run/docker.sock', '/run'] as $mount) {
            $service = ServiceHardener::withoutEscapes(['volumes' => [$mount, 'data:/data']], $env);

            $this->assertSame(['data:/data'], $service['volumes'], $mount);
        }
    }

    /**
     * What `docker compose config` (Compose v5.6.0) made of each entry: an
     * anonymous volume, a named one, or a bind from the source shown. A bind
     * outside the checkout goes; whatever Compose does not bind stays.
     *
     * @return array<string, array{0: string, 1: bool}>
     */
    public static function composeShortMounts(): array
    {
        return [
            'anonymous /anon' => ['/anon', true],
            'anonymous ./rel' => ['./rel', true],
            'anonymous ~/x' => ['~/x', true],
            'anonymous relname' => ['relname', true],
            'anonymous .' => ['.', true],
            'anonymous ../' => ['../', true],
            'anonymous /anon/' => ['/anon/', true],
            'anonymous C:\\x' => ['C:\x', true],
            'anonymous a:/etc' => ['a:/etc', true],
            'anonymous /x{' => ['/x{', true],
            'named relname:/data' => ['relname:/data', true],
            'bind of the checkout' => ['./data:/srv:ro', true],
            'bind ./{ in the checkout' => ['./{:/etc}', true],
            'bind /a' => ['/a:/b', false],
            'bind /anon, target ro' => ['/anon:ro', false],
            'bind /x read-only' => ['/x:/y:ro', false],
            'bind /x with a space' => ['/x :/y', false],
            'bind /{/../etc' => ['/{/../etc:/x}', false],
            'bind /[/../etc' => ['/[/../etc:/x]', false],
            'bind ../../../{' => ['../../../{:/x}', false],
            'bind /{/../etc, braces past the target' => ['/{/../etc:/../../home/acct/project/x}:/t', false],
            'bind é:/../../../etc, out of the checkout' => ['é:/../../../etc:/y', false],
            'bind c:\\x' => ['c:\x:/y', false],
            'bind UNC share' => ['\\\\server\share:/y', false],
        ];
    }

    #[DataProvider('composeShortMounts')]
    public function test_a_short_mount_is_judged_as_compose_reads_it(string $volume, bool $kept): void
    {
        $service = ServiceHardener::withoutEscapes(['volumes' => [$volume, 'data:/data']], [], 'acct', '/nonexistent-core-view/acct/project');

        $this->assertSame($kept ? [$volume, 'data:/data'] : ['data:/data'], $service['volumes']);
    }

    /** Compose interpolates before it splits, so a variable's value can carry the colon that makes it a bind. */
    public function test_an_interpolated_short_mount_is_split_after_interpolation(): void
    {
        $env = [
            'A' => ['/home/acct/.panelalpha/../../../etc:/../home/acct/project'],
            'B' => ['/{/../etc:/b}'],
            'DATA' => ['/var/lib/data'],
        ];
        $service = ServiceHardener::withoutEscapes(
            ['volumes' => ['${A}:/hostetc', '${B}', '${C:-/{/../etc:/c}}', '${DATA}', 'data:/data']],
            $env,
            'acct',
            '/nonexistent-core-view/acct/project'
        );

        $this->assertSame(['${DATA}', 'data:/data'], $service['volumes']);
    }

    /** Plain, single- and double-quoted YAML scalars are the same entry to Compose, and to the hardener. */
    public function test_quoting_in_yaml_does_not_change_the_verdict(): void
    {
        $yaml = <<<'YAML'
            volumes:
              - /plain
              - '/single'
              - "/double"
              - /plain/x:/y
              - '/single/x:/y:ro'
              - "/double/x:/z"
              - /{/../etc:/p}
              - '/{/../etc:/s}'
              - "/[/../etc:/d]"
            YAML;

        $service = ServiceHardener::withoutEscapes(Yaml::parse($yaml), [], 'acct', '/nonexistent-core-view/acct/project');

        $this->assertSame(['/plain', '/single', '/double'], $service['volumes']);
    }

    public function test_an_interpolated_mount_that_stays_safe_is_kept_as_written(): void
    {
        $kept = [
            '${DATA_DIR:-./data}:/data',
            '${DATA_DIR}/uploads:/uploads',
            '${VOLUME_NAME:-pgdata}:/var/lib/postgresql/data',
            './a$$b:/b',
        ];
        $service = ServiceHardener::withoutEscapes(
            ['volumes' => [...$kept, '${UNSET_ROOT}/srv:/srv', '${OUT:-/srv/app}:/o']],
            ['DATA_DIR' => ['./storage', '/home/acct/project/app']],
            'acct',
            '/nonexistent-core-view/acct/project'
        );

        // An unset variable leaves an absolute `/srv`, outside the checkout.
        $this->assertSame($kept, $service['volumes']);
    }

    public function test_a_removed_secret_or_config_is_no_longer_referenced_by_a_service(): void
    {
        [$compose, $removed] = ServiceHardener::withoutUnsafeFileSources([
            'services' => [
                'app' => [
                    'image' => 'nginx:alpine',
                    'secrets' => ['pw', ['source' => 'pw', 'target' => 'pw2'], 'token'],
                    'configs' => [['source' => 'passwd', 'target' => '/etc/x']],
                ],
                'side' => ['image' => 'alpine', 'secrets' => ['pw']],
            ],
            'secrets' => [
                'pw' => ['file' => '${PW_FILE:-/etc/shadow}'],
                'token' => ['file' => './token'],
            ],
            'configs' => ['passwd' => ['file' => '/etc/passwd']],
        ]);

        $this->assertSame(['token'], $compose['services']['app']['secrets']);
        $this->assertArrayNotHasKey('configs', $compose['services']['app']);
        $this->assertArrayNotHasKey('secrets', $compose['services']['side']);
        $this->assertSame(['token'], array_keys($compose['secrets']));
        $this->assertSame([
            'secret pw: file ${PW_FILE:-/etc/shadow}',
            'config passwd: file /etc/passwd',
        ], $removed);
    }

    public function test_a_file_backed_secret_or_config_is_checked_as_compose_interpolates_it(): void
    {
        [$compose, $removed] = ServiceHardener::withoutUnsafeFileSources([
            'secrets' => [
                'sock' => ['file' => '${NOPE:-/var/run/docker.sock}'],
                'shadow' => ['file' => '${X}/shadow'],
                'token' => ['file' => '${TOKEN_FILE:-./secrets/token}'],
                'env' => ['environment' => 'TOKEN'],
            ],
            'configs' => [
                'passwd' => ['file' => '/etc/passwd'],
                'nginx' => ['file' => './nginx.conf'],
            ],
        ], ['X' => ['/etc']]);

        $this->assertSame(['token', 'env'], array_keys($compose['secrets']));
        $this->assertSame(['nginx'], array_keys($compose['configs']));
        $this->assertSame([
            'secret sock: file ${NOPE:-/var/run/docker.sock}',
            'secret shadow: file ${X}/shadow',
            'config passwd: file /etc/passwd',
        ], $removed);
    }

    /** Tiledesk's RabbitMQ: `retries: 1` and no start period was never healthy under the 0.5 CPU cap. */
    public function test_a_capped_service_s_strict_healthcheck_gets_a_start_period(): void
    {
        $check = ['test' => ['CMD', 'nc', '-z', 'localhost', '5672'], 'interval' => '5s', 'timeout' => '15s', 'retries' => 1];
        $rabbit = ServiceHardener::harden('rabbitmq', ['image' => 'chat21/chat21-rabbitmq', 'ports' => ['5672:5672'], 'healthcheck' => $check]);
        $this->assertSame('0.50', $rabbit['cpus']);
        $this->assertSame('300s', $rabbit['healthcheck']['start_period']);
        $this->assertSame(1, $rabbit['healthcheck']['retries']);

        // An application gets 60 s; only a datastore's first boot (data directory, init scripts) needs 300.
        $app = ServiceHardener::harden('api', ['image' => 'acme/api', 'healthcheck' => $check]);
        $this->assertSame('0.75', $app['cpus']);
        $this->assertSame('60s', $app['healthcheck']['start_period']);

        // The author's own start period, CPU setting or disabled check is left alone.
        $own = ServiceHardener::harden('mongo', ['image' => 'mongo:7', 'healthcheck' => $check + ['start_period' => '20s']]);
        $this->assertSame('20s', $own['healthcheck']['start_period']);
        $sized = ServiceHardener::harden('rabbitmq', ['image' => 'rabbitmq:3', 'cpus' => '2', 'healthcheck' => $check]);
        $this->assertArrayNotHasKey('start_period', $sized['healthcheck']);
        $off = ServiceHardener::harden('app', ['image' => 'acme/app', 'healthcheck' => ['disable' => true]]);
        $this->assertSame(['disable' => true], $off['healthcheck']);
        $none = ServiceHardener::harden('app', ['image' => 'acme/app', 'healthcheck' => ['test' => ['NONE']]]);
        $this->assertArrayNotHasKey('start_period', $none['healthcheck']);
    }

    public function test_a_publishing_service_that_would_never_restart_is_given_a_policy(): void
    {
        foreach ([[], ['restart' => ''], ['restart' => false]] as $extra) {
            $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'ports' => ['8080:80']] + $extra);

            $this->assertSame('unless-stopped', $service['restart']);
        }
    }

    /** kassambara/wordpress-docker-compose's `wpcli` runs `wp shell` and exits; restarted, it looped forever. */
    public function test_a_service_that_publishes_no_port_gets_no_default_policy(): void
    {
        foreach ([[], ['restart' => ''], ['restart' => false], ['expose' => ['3000']]] as $extra) {
            $service = ServiceHardener::harden('wpcli', ['build' => './wpcli/', 'image' => 'wpcli'] + $extra);

            $this->assertArrayNotHasKey('restart', $service);
        }
        // A host-network service has its PORT published first, so it counts as publishing.
        $host = ServiceHardener::harden('web', ['image' => 'acme/web', 'network_mode' => 'host', 'environment' => ['PORT=3000']]);
        $this->assertSame('unless-stopped', $host['restart']);
    }

    public function test_a_policy_the_file_sets_is_kept_with_or_without_ports(): void
    {
        foreach (['on-failure', 'on-failure:3', 'unless-stopped', 'no'] as $policy) {
            $this->assertSame($policy, ServiceHardener::harden('worker', ['image' => 'acme/app', 'restart' => $policy])['restart']);
            $this->assertSame($policy, ServiceHardener::harden('web', ['image' => 'acme/app', 'ports' => ['80'], 'restart' => $policy])['restart']);
        }
    }

    /**
     * `always` also starts a stopped container again when the account's Docker restarts, so a project the client stopped
     * came back with the runtime; `unless-stopped` restarts it after a crash and a reboot alike, and keeps a stop.
     */
    public function test_always_becomes_unless_stopped_so_a_stopped_project_stays_stopped(): void
    {
        $this->assertSame('unless-stopped', ServiceHardener::harden('worker', ['image' => 'acme/app', 'restart' => 'always'])['restart']);
        $this->assertSame('unless-stopped', ServiceHardener::harden('web', ['image' => 'acme/app', 'ports' => ['80'], 'restart' => 'always'])['restart']);
        $this->assertSame('unless-stopped', ServiceHardener::withRestartPolicy(['image' => 'acme/app', 'restart' => 'always'])['restart']);
    }

    public function test_the_projects_own_restart_policy_is_respected(): void
    {
        // `on-failure` and `no` are deliberate choices - a one-shot migration
        // service restarted forever is worse than one that stops.
        $this->assertSame('no', ServiceHardener::harden('migrate', ['image' => 'acme/app', 'restart' => 'no'])['restart']);
    }

    public function test_a_service_with_no_memory_limit_is_given_one(): void
    {
        $this->assertSame('384m', ServiceHardener::harden('app', ['image' => 'acme/app'])['mem_limit']);
        $this->assertSame('512m', ServiceHardener::harden('db', ['image' => 'postgres:16'])['mem_limit']);
    }

    public function test_a_limit_the_project_set_is_respected(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'mem_limit' => '1g']);

        $this->assertSame('1g', $service['mem_limit']);
    }

    public function test_a_reservation_counts_as_the_project_having_decided(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'mem_reservation' => '256m']);

        $this->assertArrayNotHasKey('mem_limit', $service);
    }

    public function test_a_limit_above_the_projects_is_held_to_what_the_project_leaves_its_services(): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '8g'], 4096);

        $this->assertSame('3584m', $service['mem_limit']);
    }

    public function test_a_limit_within_the_projects_is_kept(): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '1g'], 4096);

        $this->assertSame('1g', $service['mem_limit']);
    }

    public function test_a_reservation_above_the_projects_is_held_too(): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_reservation' => '6g'], 4096);

        $this->assertSame('3584m', $service['mem_reservation']);
        $this->assertArrayNotHasKey('mem_limit', $service);
    }

    public function test_a_deploy_resources_limit_above_the_projects_is_held(): void
    {
        $service = ServiceHardener::harden('web', [
            'image' => 'nginx:alpine',
            'deploy' => ['resources' => ['limits' => ['memory' => '8G']]],
        ], 4096);

        $this->assertSame('3584m', $service['mem_limit']);
    }

    public function test_a_catalogued_datastore_above_a_small_project_is_held(): void
    {
        $service = ServiceHardener::harden('db', ['image' => 'postgres:16'], 256);

        $this->assertSame('192m', $service['mem_limit']);
    }

    public function test_the_heap_cap_follows_the_held_limit(): void
    {
        $service = ServiceHardener::harden('worker', ['image' => 'node:22-alpine', 'mem_limit' => '8g'], 4096);

        $this->assertSame('--max-old-space-size=2508', $service['environment']['NODE_OPTIONS']);
    }

    public function test_an_interpolated_limit_above_the_project_whatever_its_variable_holds_is_held(): void
    {
        $unset = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '${APP_MEMORY:-8g}'], 4096);
        $set = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '${APP_MEMORY:-8g}'], 4096, false, ['APP_MEMORY' => ['6g', null]]);

        $this->assertSame('3584m', $unset['mem_limit']);
        $this->assertSame('3584m', $set['mem_limit']);
    }

    public function test_an_interpolated_reservation_above_the_project_is_held(): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_reservation' => '${APP_RESERVED:-6g}'], 4096);

        $this->assertSame('3584m', $service['mem_reservation']);
    }

    public function test_an_interpolated_limit_that_may_fit_the_project_is_kept(): void
    {
        $service = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '${APP_MEMORY:-8g}'], 4096, false, ['APP_MEMORY' => ['1g', null]]);

        $this->assertSame('${APP_MEMORY:-8g}', $service['mem_limit']);
    }

    public function test_an_interpolated_limit_that_cannot_be_read_is_kept(): void
    {
        $unsetWithoutDefault = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '${APP_MEMORY}'], 4096);
        $processVariable = ServiceHardener::harden('web', ['image' => 'nginx:alpine', 'mem_limit' => '${HOME}'], 4096);

        $this->assertSame('${APP_MEMORY}', $unsetWithoutDefault['mem_limit']);
        $this->assertSame('${HOME}', $processVariable['mem_limit']);
    }

    public function test_the_heap_cap_follows_an_interpolated_limit(): void
    {
        $service = ServiceHardener::harden('worker', ['image' => 'node:22-alpine', 'mem_limit' => '${APP_MEMORY:-2g}'], 4096);

        $this->assertSame('--max-old-space-size=1433', $service['environment']['NODE_OPTIONS']);
    }

    public function test_the_heap_cap_fits_the_smallest_value_an_interpolated_limit_can_take(): void
    {
        $service = ServiceHardener::harden('worker', ['image' => 'node:22-alpine', 'mem_limit' => '${APP_MEMORY:-8g}'], 4096, false, ['APP_MEMORY' => ['1g', null]]);

        $this->assertSame('--max-old-space-size=716', $service['environment']['NODE_OPTIONS']);
    }

    public function test_the_heap_cap_follows_an_interpolated_limit_once_held(): void
    {
        $service = ServiceHardener::harden('worker', ['image' => 'node:22-alpine', 'mem_limit' => '${APP_MEMORY:-8g}'], 4096);

        $this->assertSame('--max-old-space-size=2508', $service['environment']['NODE_OPTIONS']);
    }

    public function test_deploy_resources_become_the_limits_this_class_speaks(): void
    {
        // Both forms on one service is not a style question: Compose rejects
        // the whole project with "can't set distinct values on 'pids_limit'
        // and 'deploy.resources.limits.pids'", and OpenCart's compose sizes
        // every service that way. The author's numbers are kept; the block
        // that cannot coexist with them is not.
        $service = ServiceHardener::harden('db', [
            'image' => 'mariadb',
            'deploy' => [
                'replicas' => 1,
                'resources' => [
                    'limits' => ['memory' => '512M', 'cpus' => '0.5'],
                    'reservations' => ['memory' => '256M'],
                ],
            ],
        ]);

        $this->assertSame(['replicas' => 1], $service['deploy']);
        $this->assertSame('512M', $service['mem_limit']);
        $this->assertSame('256M', $service['mem_reservation']);
        $this->assertSame('0.5', $service['cpus']);
        $this->assertSame(1024, $service['pids_limit']);
    }

    public function test_a_deploy_block_with_nothing_left_in_it_is_removed(): void
    {
        $service = ServiceHardener::harden('db', [
            'image' => 'mariadb',
            'deploy' => ['resources' => ['limits' => ['memory' => '512M']]],
        ]);

        $this->assertArrayNotHasKey('deploy', $service);
    }

    public function test_every_service_gets_a_process_limit(): void
    {
        // The fork-bomb cap. Nothing else in the account bounds process count.
        // 1024, not 256: the lower cap starved multi-daemon images.
        $this->assertSame(1024, ServiceHardener::harden('app', ['image' => 'acme/app'])['pids_limit']);
    }

    public function test_a_process_limit_the_project_set_is_respected(): void
    {
        // A value distinct from the default, so this proves preservation, not
        // that both happen to be 1024.
        $service = ServiceHardener::harden('app', ['image' => 'acme/app', 'pids_limit' => 4096]);

        $this->assertSame(4096, $service['pids_limit']);
    }

    public function test_cpu_shares_are_capped_lower_for_a_database(): void
    {
        // A database under load would otherwise starve the app it serves.
        $this->assertSame('0.50', ServiceHardener::harden('db', ['image' => 'postgres:16'])['cpus']);
        $this->assertSame('0.75', ServiceHardener::harden('app', ['image' => 'acme/app'])['cpus']);
    }

    public function test_a_system_projects_services_get_no_default_cpu_cap(): void
    {
        // The panel serves every customer from one container: at 0.75 of a core 29 parallel page loads took 15-26 s.
        $service = ServiceHardener::harden('panel', ['image' => 'ghcr.io/panelalpha/single-server-pro'], systemProject: true);

        $this->assertArrayNotHasKey('cpus', $service);
        $this->assertStringNotContainsString('OMP_NUM_THREADS', json_encode($service['environment'] ?? []), 'no thread pools sized to a cap it does not have');
        $this->assertSame(1024, $service['pids_limit']);
        $this->assertArrayHasKey('mem_limit', $service);
    }

    public function test_a_cpu_setting_a_system_project_made_is_kept(): void
    {
        $service = ServiceHardener::harden('panel', ['image' => 'acme/panel', 'cpus' => '8'], systemProject: true);

        $this->assertSame('8', $service['cpus']);
    }

    public function test_a_cpu_setting_the_project_made_is_respected(): void
    {
        $this->assertSame('2', ServiceHardener::harden('app', ['image' => 'acme/app', 'cpus' => '2'])['cpus']);
        $this->assertArrayNotHasKey(
            'cpus',
            ServiceHardener::harden('app', ['image' => 'acme/app', 'cpu_count' => 2])
        );
    }

    public function test_a_node_service_gets_a_heap_cap(): void
    {
        // Without it Node reads the host's memory, not the container's, and
        // the kernel kills it before V8 ever collects.
        $service = ServiceHardener::harden('app', ['image' => 'node:20-alpine']);

        $this->assertSame('--max-old-space-size=268', $service['environment']['NODE_OPTIONS']);
    }

    public function test_the_heap_cap_follows_the_containers_own_limit(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'node:20', 'mem_limit' => '1g']);

        $this->assertSame('--max-old-space-size=716', $service['environment']['NODE_OPTIONS']);
    }

    public function test_a_node_service_is_recognised_by_its_command(): void
    {
        $service = ServiceHardener::harden('worker', [
            'image' => 'acme/app',
            'command' => ['npm', 'run', 'queue'],
        ]);

        $this->assertArrayHasKey('NODE_OPTIONS', $service['environment']);
    }

    public function test_an_unidentifiable_service_gets_the_cap_anyway(): void
    {
        // A build with no image says nothing about its runtime. The cap is
        // harmless to a non-Node process and the omission is not.
        $service = ServiceHardener::harden('app', ['build' => '.']);

        $this->assertArrayHasKey('NODE_OPTIONS', $service['environment']);
    }

    public function test_a_known_non_node_runtime_is_left_alone(): void
    {
        foreach (['nginx:alpine', 'php:8.3-fpm', 'python:3.12', 'ruby:3.3', 'golang:1.22'] as $image) {
            $service = ServiceHardener::harden('app', ['image' => $image]);

            $this->assertArrayNotHasKey('NODE_OPTIONS', $service['environment'], $image);
        }
    }

    public function test_a_database_never_gets_a_node_heap_cap(): void
    {
        $service = ServiceHardener::harden('db', ['image' => 'postgres:16']);

        $this->assertArrayNotHasKey('environment', $service);
    }

    public function test_node_options_the_project_set_are_never_overwritten(): void
    {
        // A project that has tuned its own heap knows more than the default.
        $service = ServiceHardener::harden('app', [
            'image' => 'node:20',
            'environment' => ['NODE_OPTIONS' => '--max-old-space-size=2048'],
        ]);

        $this->assertSame('--max-old-space-size=2048', $service['environment']['NODE_OPTIONS']);
    }

    public function test_the_heap_cap_is_added_to_the_images_own_node_options(): void
    {
        // Overleaf's image loads through Yarn PnP in NODE_OPTIONS; a service
        // value replaces the image's, so the cap alone broke every module load.
        $pnp = '--require /overleaf/.pnp.cjs --import /overleaf/.pnp.register.mjs';
        $service = ServiceHardener::harden('sharelatex', ['image' => 'sharelatex/sharelatex:6.3.0', 'mem_limit' => '2g'], null, false, [], null, null,
            static fn (string $image): array => ['PATH=/usr/bin', "NODE_OPTIONS={$pnp}"]);

        $this->assertSame($pnp . ' --max-old-space-size=1433', $service['environment']['NODE_OPTIONS']);
    }

    public function test_a_pinned_image_is_read_by_its_digest(): void
    {
        $digest = 'sha256:' . str_repeat('d', 64);
        $asked = [];
        ServiceHardener::harden('sharelatex', ['image' => "sharelatex/sharelatex:6.3.0@{$digest}"], null, false, [], null, null,
            static function (string $image) use (&$asked): array {
                $asked[] = $image;

                return [];
            });
        ServiceHardener::harden('app', ['image' => "localhost:5000/acme/app@{$digest}"], null, false, [], null, null,
            static function (string $image) use (&$asked): array {
                $asked[] = $image;

                return [];
            });

        $this->assertSame(["sharelatex/sharelatex@{$digest}", "localhost:5000/acme/app@{$digest}"], $asked);
    }

    public function test_an_image_whose_own_heap_cap_fits_the_container_is_left_alone(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/node-app',
            'mem_limit' => '4g',
        ], null, false, [], null, null,
            static fn (string $image): array => ['NODE_OPTIONS=--max-old-space-size=2508']);

        $this->assertArrayNotHasKey('NODE_OPTIONS', $service['environment']);
    }

    public function test_an_image_asking_for_more_heap_than_the_container_holds_is_held_to_it(): void
    {
        // ToolJet CE: the image ships --max-old-space-size=4096, the recipe caps the
        // container at 1536m, and the boot is OOM-killed by the cgroup.
        $service = ServiceHardener::harden('tooljet', [
            'image' => 'tooljet/tooljet-ce:v3.20.235-lts',
            'mem_limit' => '1536m',
            'command' => 'npm run start:prod',
        ], 2048, false, [], null, null,
            static fn (string $image): array => [
                'NODE_ENV=production',
                'NODE_OPTIONS=--max-old-space-size=4096',
            ]);

        $this->assertSame('--max-old-space-size=1075', $service['environment']['NODE_OPTIONS']);
    }

    public function test_the_images_other_options_survive_the_lowered_heap_cap(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'acme/node-app',
            'mem_limit' => '512m',
        ], null, false, [], null, null,
            static fn (string $image): array => ['NODE_OPTIONS=--require $HOME/pnp.cjs --max-old-space-size=4096 --enable-source-maps']);

        $this->assertSame('--require $$HOME/pnp.cjs --max-old-space-size=358 --enable-source-maps', $service['environment']['NODE_OPTIONS']);
    }

    public function test_an_image_without_node_options_gets_the_plain_cap(): void
    {
        $asked = [];
        $service = ServiceHardener::harden('app', ['image' => 'node:20-alpine'], null, false, [], null, null,
            static function (string $image) use (&$asked): array {
                $asked[] = $image;

                return ['PATH=/usr/bin', 'NODE_VERSION=20.18.0'];
            });

        $this->assertSame('--max-old-space-size=268', $service['environment']['NODE_OPTIONS']);
        $this->assertSame(['node:20-alpine'], $asked);
    }

    public function test_the_images_node_options_are_not_interpolated_by_compose(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/node-app'], null, false, [], null, null,
            static fn (string $image): array => ['NODE_OPTIONS=--require $HOME/hook.js']);

        $this->assertSame('--require $$HOME/hook.js --max-old-space-size=268', $service['environment']['NODE_OPTIONS']);
    }

    public function test_the_image_is_not_read_when_the_service_sets_node_options_or_builds(): void
    {
        $asked = [];
        $read = static function (string $image) use (&$asked): array {
            $asked[] = $image;

            return ['NODE_OPTIONS=--require /pnp.cjs'];
        };
        $own = ServiceHardener::harden('app', [
            'image' => 'node:20',
            'environment' => ['NODE_OPTIONS' => '--max-old-space-size=2048'],
        ], null, false, [], null, null, $read);
        $built = ServiceHardener::harden('app', ['image' => 'acme/app', 'build' => '.'], null, false, [], null, null, $read);

        $this->assertSame('--max-old-space-size=2048', $own['environment']['NODE_OPTIONS']);
        $this->assertSame('--max-old-space-size=268', $built['environment']['NODE_OPTIONS']);
        $this->assertSame([], $asked);
    }

    public function test_the_heap_cap_is_appended_in_the_projects_own_form(): void
    {
        $service = ServiceHardener::harden('app', [
            'image' => 'node:20',
            'environment' => ['APP_ENV=production'],
        ]);

        $this->assertSame(
            ['APP_ENV=production', 'NODE_OPTIONS=--max-old-space-size=268', 'OMP_NUM_THREADS=1', 'MKL_NUM_THREADS=1', 'OPENBLAS_NUM_THREADS=1'],
            $service['environment']
        );
    }

    public function test_thread_pools_are_sized_to_the_cpu_quota_not_the_hosts_cores(): void
    {
        // Kokoro under cpus: 0.75 ran torch with one thread per host core:
        // 57.5 s per request against 2.3 s with the pool matched to the quota.
        $default = ServiceHardener::harden('kokoro', ['image' => 'ghcr.io/remsky/kokoro-fastapi-cpu:v0.9.0']);
        $raised = ServiceHardener::harden('kokoro', ['image' => 'python:3.12', 'cpus' => '2.5']);
        $own = ServiceHardener::harden('kokoro', [
            'image' => 'python:3.12',
            'cpus' => 2,
            'environment' => ['OMP_NUM_THREADS=4'],
        ]);

        $this->assertSame('1', $default['environment']['OMP_NUM_THREADS']);
        $this->assertSame('1', $default['environment']['OPENBLAS_NUM_THREADS']);
        $this->assertSame('3', $raised['environment']['MKL_NUM_THREADS']);
        $this->assertSame(['OMP_NUM_THREADS=4', 'MKL_NUM_THREADS=2', 'OPENBLAS_NUM_THREADS=2'], $own['environment']);
    }

    /**
     * limbas: `image: postgres` resolves to 18, whose entrypoint refuses
     * to start while /var/lib/postgresql/data is a mount point.
     */
    public function test_a_postgres_volume_at_the_legacy_path_is_named_as_pgdata(): void
    {
        $service = ServiceHardener::harden('limbas_pgsql', [
            'image' => 'postgres',
            'volumes' => ['postgres-data:/var/lib/postgresql/data'],
            'environment' => ['POSTGRES_USER' => 'limbasuser'],
        ]);

        $this->assertSame('/var/lib/postgresql/data', $service['environment']['PGDATA']);
        $this->assertSame('limbasuser', $service['environment']['POSTGRES_USER']);
    }

    public function test_the_legacy_postgres_path_is_matched_in_every_form(): void
    {
        $long = ServiceHardener::harden('db', [
            'image' => 'docker.io/postgis/postgis:18-3.5',
            'volumes' => [['type' => 'volume', 'source' => 'pg', 'target' => '/var/lib/postgresql/data/']],
            'environment' => ['POSTGRES_PASSWORD=x'],
        ]);
        $this->assertSame(['POSTGRES_PASSWORD=x', 'PGDATA=/var/lib/postgresql/data'], $long['environment']);

        $bind = ServiceHardener::harden('db', ['image' => 'postgres:18-alpine', 'volumes' => ['./pgdata:/var/lib/postgresql/data:rw']]);
        $this->assertSame(['PGDATA' => '/var/lib/postgresql/data'], $bind['environment']);

        $anonymous = ServiceHardener::harden('db', ['image' => 'postgres', 'volumes' => ['/var/lib/postgresql/data']]);
        $this->assertSame(['PGDATA' => '/var/lib/postgresql/data'], $anonymous['environment']);
        $this->assertSame(['/var/lib/postgresql/data'], $anonymous['volumes']);
    }

    public function test_pgdata_is_left_alone_when_set_or_when_nothing_mounts_the_legacy_path(): void
    {
        $own = ServiceHardener::harden('db', [
            'image' => 'postgres:18',
            'volumes' => ['pg:/var/lib/postgresql/data'],
            'environment' => ['PGDATA' => '/var/lib/postgresql/data/pgdata'],
        ]);
        $this->assertSame(['PGDATA' => '/var/lib/postgresql/data/pgdata'], $own['environment']);

        $modern = ServiceHardener::harden('db', ['image' => 'postgres:18', 'volumes' => ['pg:/var/lib/postgresql']]);
        $this->assertArrayNotHasKey('environment', $modern);

        $other = ServiceHardener::harden('db', ['image' => 'mysql:8', 'volumes' => ['d:/var/lib/postgresql/data']]);
        $this->assertArrayNotHasKey('environment', $other);
    }

    /**
     * GeoPulse: `pg_isready` on the socket passes against the init's temporary server, which listens on no TCP
     * port, so a backend waiting for it healthy is then refused on geopulse-postgres:5432.
     */
    #[DataProvider('postgresReadinessChecks')]
    public function test_a_postgres_readiness_check_asks_over_tcp(string $image, mixed $test, mixed $expected): void
    {
        $service = ServiceHardener::harden('db', ['image' => $image, 'healthcheck' => ['test' => $test, 'interval' => '5s']]);

        $this->assertSame($expected, $service['healthcheck']['test']);
        $this->assertSame('5s', $service['healthcheck']['interval']);
    }

    /** @return array<string, array{string, mixed, mixed}> */
    public static function postgresReadinessChecks(): array
    {
        return [
            'CMD-SHELL' => [
                'postgis/postgis:18-3.6',
                ['CMD-SHELL', 'pg_isready -U ${GEOPULSE_POSTGRES_USERNAME} -d ${GEOPULSE_POSTGRES_DB}'],
                ['CMD-SHELL', 'pg_isready -h localhost -U ${GEOPULSE_POSTGRES_USERNAME} -d ${GEOPULSE_POSTGRES_DB}'],
            ],
            'CMD' => ['postgres:17', ['CMD', 'pg_isready', '-U', 'app'], ['CMD', 'pg_isready', '-h', 'localhost', '-U', 'app']],
            'bare CMD' => ['postgres:17', ['CMD', 'pg_isready'], ['CMD', 'pg_isready', '-h', 'localhost']],
            'string' => ['postgres:16-alpine', 'pg_isready -U app || exit 1', 'pg_isready -h localhost -U app || exit 1'],
            'full path, chained' => [
                'docker.io/library/postgres:18',
                ['CMD-SHELL', '/usr/bin/pg_isready -U app && psql -U app -c "select 1"'],
                ['CMD-SHELL', '/usr/bin/pg_isready -h localhost -U app && psql -U app -c "select 1"'],
            ],
            'pgvector alias' => ['pgvector/pgvector:pg17', ['CMD-SHELL', 'pg_isready'], ['CMD-SHELL', 'pg_isready -h localhost']],
        ];
    }

    #[DataProvider('readinessChecksLeftAlone')]
    public function test_a_readiness_check_that_already_names_a_host_or_is_not_postgres_is_left_alone(array $service): void
    {
        $hardened = ServiceHardener::harden('db', $service);

        $this->assertSame($service['healthcheck']['test'], $hardened['healthcheck']['test']);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function readinessChecksLeftAlone(): array
    {
        $pg = static fn (mixed $test, array $more = []): array => [['image' => 'postgres:17', 'healthcheck' => ['test' => $test], ...$more]];

        return [
            '-h' => $pg(['CMD-SHELL', 'pg_isready -h db -U app']),
            '-h glued' => $pg(['CMD', 'pg_isready', '-hdb']),
            '--host' => $pg(['CMD', 'pg_isready', '--host=localhost']),
            'conninfo' => $pg(['CMD-SHELL', 'pg_isready -d "host=db dbname=app"']),
            'uri' => $pg(['CMD-SHELL', 'pg_isready -d postgres://app@db/app']),
            'PGHOST in the command' => $pg(['CMD-SHELL', 'PGHOST=db pg_isready']),
            'PGHOST in the environment' => $pg(['CMD', 'pg_isready'], ['environment' => ['PGHOST' => '/tmp']]),
            'another check' => $pg(['CMD-SHELL', 'psql -U app -c "select 1"']),
            'NONE' => $pg(['NONE']),
            'not postgres' => [['image' => 'mysql:8', 'healthcheck' => ['test' => ['CMD-SHELL', 'pg_isready']]]],
            'a word containing it' => $pg(['CMD-SHELL', 'my_pg_isready.sh']),
        ];
    }

    public function test_a_postgres_service_without_a_healthcheck_gets_none(): void
    {
        $this->assertArrayNotHasKey('healthcheck', ServiceHardener::harden('db', ['image' => 'postgres:17']));
    }

    /** An app logging every request filled the account's quota through an uncapped json-file log. */
    public function test_a_service_without_logging_gets_a_rotated_log(): void
    {
        $service = ServiceHardener::harden('app', ['image' => 'acme/app']);

        $this->assertSame(['driver' => 'json-file', 'options' => ['max-size' => '10m', 'max-file' => '3']], $service['logging']);
    }

    public function test_a_json_file_log_without_a_size_gets_one_and_any_other_log_is_kept(): void
    {
        $sized = ServiceHardener::harden('app', ['image' => 'a', 'logging' => ['driver' => 'json-file', 'options' => ['max-size' => '50m']]]);
        $this->assertSame(['max-size' => '50m'], $sized['logging']['options']);

        $unsized = ServiceHardener::harden('app', ['image' => 'a', 'logging' => ['options' => ['labels' => 'x']]]);
        $this->assertSame(['labels' => 'x', 'max-size' => '10m', 'max-file' => '3'], $unsized['logging']['options']);

        $none = ServiceHardener::harden('app', ['image' => 'a', 'logging' => ['driver' => 'none']]);
        $this->assertSame(['driver' => 'none'], $none['logging']);
    }
}
