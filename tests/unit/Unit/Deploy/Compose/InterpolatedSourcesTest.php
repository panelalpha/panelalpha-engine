<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\InterpolatedSources;
use PHPUnit\Framework\TestCase;

class InterpolatedSourcesTest extends TestCase
{
    private const RUN_FILE = <<<'YAML'
services:
  app:
    image: nginx:alpine
    volumes:
      - ${ESCAPE_DIR:-./safe}:/srv/escape
      - /var/lib/lxcfs/proc/cpuinfo:/proc/cpuinfo:ro
      - data:/data
    env_file: ${EXTRA_ENV:-.env}
volumes:
  data:
    driver_opts:
      type: tmpfs
      o: ${DATA_OPTS:-size=10m}
      device: tmpfs
YAML;

    public function test_a_file_whose_variables_keep_their_safe_values_reaches_nothing_refused(): void
    {
        $this->assertSame([], InterpolatedSources::refusedIn(self::RUN_FILE, [], 'shop', '/home/shop/project'));
    }

    public function test_a_variable_set_to_a_host_path_is_refused_where_the_file_names_it(): void
    {
        $refused = InterpolatedSources::refusedIn(self::RUN_FILE, [
            'ESCAPE_DIR' => ['/var/run'],
            'EXTRA_ENV' => ['/etc/shadow'],
            'DATA_OPTS' => ['rbind'],
        ], 'shop', '/home/shop/project');

        $this->assertSame([
            'app: ${ESCAPE_DIR:-./safe}:/srv/escape',
            'app: ${EXTRA_ENV:-.env}',
            'volume data: driver_opts',
        ], $refused);
    }

    public function test_an_override_tag_is_no_way_around_the_check(): void
    {
        $raw = "services: !override\n  app:\n    volumes: !reset ['\${ESCAPE_DIR}:/srv']\n";

        $this->assertSame(['app: ${ESCAPE_DIR}:/srv'], InterpolatedSources::refusedIn($raw, ['ESCAPE_DIR' => ['/']], 'shop', '/home/shop/project'));
    }

    public function test_a_build_context_named_by_a_variable_is_checked(): void
    {
        $raw = "services:\n  app:\n    build:\n      context: \${CTX:-.}\n";

        $this->assertNotSame([], InterpolatedSources::refusedIn($raw, ['CTX' => ['/etc']], 'shop', '/home/shop/project'));
        $this->assertSame([], InterpolatedSources::refusedIn($raw, [], 'shop', '/home/shop/project'));
    }
}
