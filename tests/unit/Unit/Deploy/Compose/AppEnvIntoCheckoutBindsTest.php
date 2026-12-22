<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\RuntimeSidecars;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * The build that stands in for a compose app service gets the service's env but none of its binds. A key naming
 * a file inside a bound directory (github.com/biniamf/ai-reverse-engineering: `LOG_FILE: /var/log/revdeck/web.log`
 * on `./data/logs:/var/log/revdeck`) made the app die at boot opening it, and restart-loop.
 */
class AppEnvIntoCheckoutBindsTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function revdeck(): array
    {
        return RuntimeSidecars::fromYaml(str_replace('LOOPBACK', TestNetwork::LOOPBACK, <<<'YAML'
        services:
          ghidra:
            image: biniamfd/ghidra-headless-rest:1.2.1
            ports: ["LOOPBACK:9090:9090"]
            volumes: ["./data/ghidra_projects:/data/ghidra_projects"]
          web:
            build:
              context: .
              dockerfile: webui/Dockerfile
            depends_on: [ghidra]
            environment:
              GHIDRA_API_BASE: "http://ghidra:9090"
              CHATS_DIR: "/data/chats"
              LOG_FILE: "/var/log/revdeck/web.log"
              LOG_LEVEL: "${LOG_LEVEL:-INFO}"
              CONFIG_FILE: "/etc/revdeck/app.yaml"
            ports: ["LOOPBACK:5000:5000"]
            volumes:
              - ./data/chats:/data/chats
              - ./data/logs:/var/log/revdeck
        YAML), false, null, 'github.com/biniamf/ai-reverse-engineering');
    }

    public function test_a_file_inside_a_bound_directory_is_left_out_of_the_app_env(): void
    {
        $env = self::revdeck()['app_env'];

        $this->assertArrayNotHasKey('LOG_FILE', $env);
    }

    /** A directory the app creates itself, a level, a file outside every bind. */
    public function test_the_rest_of_the_app_env_is_carried_as_before(): void
    {
        $env = self::revdeck()['app_env'];

        $this->assertSame('/data/chats', $env['CHATS_DIR'] ?? null);
        $this->assertSame('INFO', $env['LOG_LEVEL'] ?? null);
        $this->assertSame('/etc/revdeck/app.yaml', $env['CONFIG_FILE'] ?? null);
    }

    public function test_the_left_out_key_is_reported_with_its_bind(): void
    {
        $this->assertSame(
            ['web: LOG_FILE (./data/logs:/var/log/revdeck)'],
            self::revdeck()['unmounted_app_env']
        );
    }

    public function test_the_long_form_bind_counts_and_a_named_volume_does_not(): void
    {
        $result = RuntimeSidecars::fromYaml(<<<'YAML'
        services:
          redis:
            image: redis:7
          web:
            build: .
            depends_on: [redis]
            environment:
              LOG_FILE: /var/log/app/web.log
              STATE_FILE: /var/lib/app/state.json
            volumes:
              - type: bind
                source: ./logs
                target: /var/log/app
              - appdata:/var/lib/app
        volumes:
          appdata: {}
        YAML, false, null, 'github.com/acme/web');

        $this->assertArrayNotHasKey('LOG_FILE', $result['app_env']);
        $this->assertSame('/var/lib/app/state.json', $result['app_env']['STATE_FILE'] ?? null);
    }

    public function test_a_file_in_the_bound_checkout_root_stays(): void
    {
        $result = RuntimeSidecars::fromYaml(<<<'YAML'
        services:
          redis:
            image: redis:7
          web:
            build: .
            depends_on: [redis]
            environment: [SETTINGS=/app/config/settings.json]
            volumes: ['./:/app', '.:/srv']
        YAML, false, null, 'github.com/acme/web');

        $this->assertSame('/app/config/settings.json', $result['app_env']['SETTINGS'] ?? null);
        $this->assertSame([], $result['unmounted_app_env']);
    }
}
