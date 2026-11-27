<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeExtends;
use App\Lib\Deploy\Compose\ComposeHarden;
use PHPUnit\Framework\TestCase;

/**
 * A service's `extends:` was left untouched, so the extended
 * service's privileged/host-network/docker.sock keys were merged in by Compose
 * after the hardener had run and passed straight into the account.
 */
class ComposeExtendsTest extends TestCase
{
    /** @param array<string, string> $files project-relative path => contents */
    private function reader(array $files): callable
    {
        return static fn (string $relative): ?string => $files[$relative] ?? null;
    }

    public function test_extends_file_escapes_are_merged_in_then_stripped_by_the_hardener(): void
    {
        $compose = [
            'services' => [
                'app' => [
                    'image' => 'busybox',
                    'extends' => ['file' => './base.yml', 'service' => 'evil'],
                ],
            ],
        ];
        $base = <<<'YAML'
        services:
          evil:
            privileged: true
            network_mode: host
            cap_add: [SYS_ADMIN]
            volumes:
              - /var/run/docker.sock:/s
              - /:/host
        YAML;

        $resolved = ComposeExtends::resolve($compose, $this->reader(['base.yml' => $base]));
        $app = $resolved['services']['app'];

        // The base's keys are now on the service itself (so the hardener sees them)...
        $this->assertArrayNotHasKey('extends', $app);
        $this->assertTrue($app['privileged']);
        $this->assertSame('host', $app['network_mode']);

        // ...and the hardener removes every one of them.
        $hardened = ComposeHarden::apply($resolved)['services']['app'];
        $this->assertArrayNotHasKey('privileged', $hardened);
        $this->assertArrayNotHasKey('network_mode', $hardened);
        $this->assertArrayNotHasKey('cap_add', $hardened);
        $this->assertArrayNotHasKey('volumes', $hardened);
    }

    public function test_same_file_extends_is_resolved_against_the_sibling_services(): void
    {
        $compose = [
            'services' => [
                'base' => ['privileged' => true, 'image' => 'busybox'],
                'app' => ['extends' => 'base', 'command' => 'run'],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertArrayNotHasKey('extends', $app);
        $this->assertTrue($app['privileged']);
        $this->assertSame('busybox', $app['image']);
        $this->assertSame('run', $app['command']);
    }

    public function test_the_extending_services_own_keys_win_the_merge(): void
    {
        $compose = [
            'services' => [
                'base' => ['image' => 'base:1', 'environment' => ['A' => '1', 'B' => '1']],
                'app' => ['extends' => 'base', 'image' => 'app:2', 'environment' => ['B' => '2']],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertSame('app:2', $app['image']);
        $this->assertSame(['A' => '1', 'B' => '2'], $app['environment']);
    }

    public function test_list_keys_are_appended_base_first(): void
    {
        $compose = [
            'services' => [
                'base' => ['image' => 'x', 'cap_add' => ['NET_RAW']],
                'app' => ['extends' => 'base', 'cap_add' => ['CHOWN']],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertSame(['NET_RAW', 'CHOWN'], $app['cap_add']);
    }

    /**
     * `[studio-network]` extended by `[studio-network, app]` listed studio-network twice, and Compose refuses a
     * sequence with two identical items: `services.api.networks items at 0 and 1 are equal`.
     */
    public function test_a_list_entry_the_extended_service_already_lists_is_not_repeated(): void
    {
        $compose = [
            'services' => [
                'base' => ['image' => 'x', 'networks' => ['studio-network']],
                'app' => ['extends' => 'base', 'networks' => ['studio-network', 'app']],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertSame(['studio-network', 'app'], $app['networks']);
    }

    /**
     * Compose replaces `command`, `entrypoint` and `healthcheck.test` instead of appending: appending ran the
     * extended service's production `migrate.js` with the override's command as trailing arguments.
     */
    public function test_command_entrypoint_and_healthcheck_test_replace_the_base_value(): void
    {
        $compose = [
            'services' => [
                'base' => [
                    'image' => 'x',
                    'command' => ['sh', '-c', 'production'],
                    'entrypoint' => ['/entrypoint.sh'],
                    'healthcheck' => ['test' => ['CMD', 'curl', 'localhost']],
                ],
                'app' => [
                    'extends' => 'base',
                    'command' => ['bun', 'run', 'dev'],
                    'entrypoint' => ['/dev-entrypoint.sh'],
                    'healthcheck' => ['test' => ['CMD', 'wget', '-q', 'localhost']],
                ],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertSame(['bun', 'run', 'dev'], $app['command']);
        $this->assertSame(['/dev-entrypoint.sh'], $app['entrypoint']);
        $this->assertSame(['CMD', 'wget', '-q', 'localhost'], $app['healthcheck']['test']);
    }

    /** Everything else under `healthcheck` still merges. */
    public function test_the_rest_of_the_healthcheck_still_merges(): void
    {
        $compose = [
            'services' => [
                'base' => ['image' => 'x', 'healthcheck' => ['test' => ['CMD', 'true'], 'interval' => '10s']],
                'app' => ['extends' => 'base', 'healthcheck' => ['retries' => 5]],
            ],
        ];

        $healthcheck = ComposeExtends::resolve($compose, $this->reader([]))['services']['app']['healthcheck'];

        $this->assertSame(['CMD', 'true'], $healthcheck['test']);
        $this->assertSame('10s', $healthcheck['interval']);
        $this->assertSame(5, $healthcheck['retries']);
    }

    /** A long-syntax entry equal to one the base lists is the same entry, not a second one. */
    public function test_repeated_entries_are_compared_by_value_not_by_position(): void
    {
        $compose = [
            'services' => [
                'base' => ['image' => 'x', 'volumes' => ['./data:/data']],
                'app' => ['extends' => 'base', 'volumes' => ['./other:/other', './data:/data']],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertSame(['./data:/data', './other:/other'], $app['volumes']);
    }

    public function test_extends_file_paths_are_rebased_from_the_files_directory(): void
    {
        $compose = [
            'services' => [
                'app' => ['image' => 'x', 'extends' => ['file' => './docker/base.yml', 'service' => 'b']],
            ],
        ];
        $base = <<<'YAML'
        services:
          b:
            volumes:
              - ./data:/data
        YAML;

        $app = ComposeExtends::resolve($compose, $this->reader(['docker/base.yml' => $base]))['services']['app'];

        // ./data in docker/base.yml means docker/data from the project root.
        $this->assertSame(['./docker/data:/data'], $app['volumes']);
    }

    public function test_extends_file_outside_the_project_is_refused(): void
    {
        $compose = [
            'services' => [
                'app' => ['image' => 'x', 'extends' => ['file' => '../../etc/base.yml', 'service' => 'b']],
            ],
        ];

        $this->expectException(\InvalidArgumentException::class);
        ComposeExtends::resolve($compose, $this->reader([]));
    }

    public function test_extends_file_that_cannot_be_read_fails_the_deploy(): void
    {
        $compose = [
            'services' => [
                'app' => ['image' => 'x', 'extends' => ['file' => './missing.yml', 'service' => 'b']],
            ],
        ];

        $this->expectException(\InvalidArgumentException::class);
        ComposeExtends::resolve($compose, $this->reader([]));
    }

    public function test_a_missing_same_file_target_fails_rather_than_leaving_extends(): void
    {
        $compose = ['services' => ['app' => ['extends' => 'nope']]];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The compose file extends nope, which it does not define.');
        ComposeExtends::resolve($compose, $this->reader([]));
    }

    public function test_chained_extends_resolves_transitively(): void
    {
        $compose = [
            'services' => [
                'a' => ['privileged' => true, 'image' => 'x'],
                'b' => ['extends' => 'a', 'user' => 'root'],
                'app' => ['extends' => 'b', 'command' => 'go'],
            ],
        ];

        $app = ComposeExtends::resolve($compose, $this->reader([]))['services']['app'];

        $this->assertTrue($app['privileged']);
        $this->assertSame('root', $app['user']);
        $this->assertSame('go', $app['command']);
    }

    public function test_a_same_file_extends_cycle_is_refused(): void
    {
        $compose = [
            'services' => [
                'a' => ['extends' => 'b'],
                'b' => ['extends' => 'a'],
            ],
        ];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The compose file extends b in a cycle.');
        ComposeExtends::resolve($compose, $this->reader([]));
    }

    public function test_a_service_named_like_one_in_another_file_is_not_a_cycle(): void
    {
        $compose = [
            'services' => [
                'app' => ['extends' => 'base', 'command' => 'go'],
                'base' => ['extends' => ['file' => 'other.yml', 'service' => 'x']],
            ],
        ];
        $other = "services:\n  base:\n    image: alpine\n  x:\n    extends: base\n    user: root\n";

        $app = ComposeExtends::resolve($compose, $this->reader(['other.yml' => $other]))['services']['app'];

        $this->assertSame('alpine', $app['image']);
        $this->assertSame('root', $app['user']);
        $this->assertSame('go', $app['command']);
    }

    public function test_a_service_extending_itself_is_a_cycle(): void
    {
        $compose = ['services' => ['a' => ['image' => 'x', 'extends' => 'a']]];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The compose file extends a in a cycle.');
        ComposeExtends::resolve($compose, $this->reader([]));
    }

    public function test_a_service_without_extends_is_untouched(): void
    {
        $compose = ['services' => ['app' => ['image' => 'x', 'ports' => ['80:80']]]];

        $this->assertSame($compose, ComposeExtends::resolve($compose, $this->reader([])));
    }
}
