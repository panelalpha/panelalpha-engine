<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeYaml;
use App\Lib\Deploy\Compose\RunFileEscapes;
use PHPUnit\Framework\TestCase;

class RunFileEscapesTest extends TestCase
{
    private const PROJECT = '/home/shop/project';

    private const COMPOSER_CACHE = '/home/shop/.cache/composer';

    private const RUN_FILE = <<<'YAML'
services:
  app:
    image: nginx:alpine
    volumes:
      - ${ESCAPE_DIR:-./safe}:/srv/escape
      - ./:/usr/share/nginx/html:ro
      - /var/lib/lxcfs/proc/cpuinfo:/proc/cpuinfo:ro
      - type: bind
        source: /var/lib/lxcfs/proc/meminfo
        target: /proc/meminfo
      - /home/shop/.cache/composer:/var/cache/pa-composer
      - /home/shop/.panelalpha/data:/data
      - data:/var/lib/data
    env_file: ${EXTRA_ENV:-.env}
    cap_add: [NET_BIND_SERVICE]
    sysctls:
      net.ipv4.ping_group_range: 0 2147483647
    network_mode: service:db
  db:
    image: mariadb:11
volumes:
  data:
    driver_opts:
      type: tmpfs
      o: ${DATA_OPTS:-size=10m}
      device: tmpfs
YAML;

    public function test_a_file_the_engine_wrote_reaches_nothing_refused(): void
    {
        $this->assertSame([], $this->escapes(self::RUN_FILE));
    }

    public function test_a_variable_set_to_a_host_path_is_refused_where_the_file_names_it(): void
    {
        $refused = $this->escapes(self::RUN_FILE, [
            'ESCAPE_DIR' => ['/var/run'],
            'EXTRA_ENV' => ['/etc/shadow'],
            'DATA_OPTS' => ['rbind'],
        ]);

        $this->assertSame([
            'app: volume ${ESCAPE_DIR:-./safe}:/srv/escape',
            'app: env_file ${EXTRA_ENV:-.env}',
            'volume data: driver_opts',
        ], $refused);
    }

    public function test_an_entry_written_into_the_file_after_the_deploy_is_refused(): void
    {
        $raw = <<<'YAML'
services:
  app:
    image: nginx:alpine
    privileged: true
    network_mode: host
    use_api_socket: true
    post_start: [{command: id, privileged: true}]
    cap_add: [SYS_ADMIN, CHOWN]
    sysctls: [kernel.core_pattern=|/tmp/x]
    volumes:
      - /var/run/docker.sock:/srv/docker.sock
      - /etc/hostname:/proc/hostname
      - /var/lib/lxcfs/proc/cpuinfo:/srv/cpuinfo
YAML;

        $this->assertSame([
            'app: privileged',
            'app: use_api_socket',
            'app: network_mode: host',
            'app: post_start: privileged',
            'app: cap_add SYS_ADMIN',
            'app: sysctl kernel.core_pattern',
            'app: volume /var/run/docker.sock:/srv/docker.sock',
            'app: volume /etc/hostname:/proc/hostname',
            'app: volume /var/lib/lxcfs/proc/cpuinfo:/srv/cpuinfo',
        ], $this->escapes($raw));
    }

    public function test_the_composer_cache_is_allowed_only_where_the_engine_binds_it(): void
    {
        $raw = "services:\n  app:\n    volumes:\n      - /home/shop/.cache/composer:/srv/cache\n";

        $this->assertSame(['app: volume /home/shop/.cache/composer:/srv/cache'], $this->escapes($raw));
    }

    public function test_an_include_an_override_tag_and_an_unreadable_file_are_refused(): void
    {
        $this->assertSame(['include'], $this->escapes("include:\n  - /home/other/project/compose.yml\nservices: {}\n"));
        $this->assertSame(
            ['app: volume ${ESCAPE_DIR}:/srv'],
            $this->escapes("services: !override\n  app:\n    volumes: !reset ['\${ESCAPE_DIR}:/srv']\n", ['ESCAPE_DIR' => ['/']])
        );
        $this->assertSame(['the file cannot be read'], RunFileEscapes::in(null, [], 'shop', self::PROJECT, self::COMPOSER_CACHE));
    }

    public function test_a_volume_that_binds_a_path_under_the_checkout_is_judged_by_where_it_leads(): void
    {
        $file = static fn (string $device): string => "services:\n  app:\n    volumes:\n      - {type: '\${KIND:-volume}', source: data, target: /data}\n"
            ."volumes:\n  data:\n    driver_opts: {type: none, o: bind, device: '{$device}'}\n";

        $this->assertSame([], $this->escapes($file('$PWD/data')));
        $this->assertSame([], $this->escapes($file('${PWD}')));
        $this->assertSame(['volume data: driver_opts'], $this->escapes($file('$PWD/../docker')));
        $this->assertSame(['volume data: driver_opts'], $this->escapes($file('${PWD}/../../../run')));
        $this->assertSame(['volume data: driver_opts'], $this->escapes($file('/run')));
    }

    public function test_a_build_context_named_by_a_variable_is_checked(): void
    {
        $raw = "services:\n  app:\n    build:\n      context: \${CTX:-.}\n";

        $this->assertNotSame([], $this->escapes($raw, ['CTX' => ['/etc']]));
        $this->assertSame([], $this->escapes($raw));
    }

    /**
     * @param  array<string, list<?string>>  $env
     * @return list<string>
     */
    private function escapes(string $raw, array $env = []): array
    {
        return RunFileEscapes::in(ComposeYaml::parse($raw), $env, 'shop', self::PROJECT, self::COMPOSER_CACHE);
    }
}
