<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeOverride;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * An override key that kept one allowed entry was not reported, so the whole service was layered as written:
 * `cap_add: [SYS_ADMIN, CHOWN]` kept SYS_ADMIN and `env_file: [ok.env, /etc/passwd]` read the account's passwd.
 */
class ComposeOverridePartialListTest extends TestCase
{
    private const PROJECT = '/nonexistent-core-view/acct/project';

    public function test_a_forbidden_capability_and_env_file_beside_allowed_ones_are_removed(): void
    {
        $raw = "services:\n  web:\n    cap_add: [SYS_ADMIN, CHOWN]\n    env_file: [ok.env, /etc/passwd]\n";

        $result = $this->harden($raw);

        $this->assertSame(['web: cap_add SYS_ADMIN', 'web: env_file /etc/passwd'], $result['removed']);
        $web = Yaml::parse((string) $result['yaml'])['services']['web'];
        $this->assertSame(['cap_add' => ['CHOWN'], 'env_file' => ['ok.env']], $web);
    }

    public function test_an_env_file_given_as_a_path_map_beside_an_allowed_one_is_removed(): void
    {
        $raw = <<<'YAML'
        services:
          web:
            env_file:
              - .env
              - path: /etc/shadow
                required: false
        YAML;

        $result = $this->harden($raw);

        $this->assertSame(['web: env_file /etc/shadow'], $result['removed']);
        $this->assertSame(['.env'], Yaml::parse((string) $result['yaml'])['services']['web']['env_file']);
    }

    /** sysctls as a map and as `key=value` entries, ulimits memlock beside another limit. */
    public function test_a_host_sysctl_or_a_memlock_limit_beside_an_allowed_one_is_removed(): void
    {
        $raw = <<<'YAML'
        services:
          web:
            sysctls:
              net.ipv4.ping_group_range: 0 1
              kernel.shmmax: 1
            ulimits:
              memlock: -1
              nproc: 100
          worker:
            sysctls: [net.ipv4.ping_group_range=0 1, kernel.core_pattern=|/tmp/x]
        YAML;

        $result = $this->harden($raw);

        $this->assertSame([
            'web: sysctls kernel.shmmax',
            'web: ulimits memlock',
            'worker: sysctls kernel.core_pattern=|/tmp/x',
        ], $result['removed']);
        $services = Yaml::parse((string) $result['yaml'])['services'];
        $this->assertSame(['net.ipv4.ping_group_range' => '0 1'], $services['web']['sysctls']);
        $this->assertSame(['nproc' => 100], $services['web']['ulimits']);
        $this->assertSame(['net.ipv4.ping_group_range=0 1'], $services['worker']['sysctls']);
    }

    /** DAC_READ_SEARCH (open_by_handle_at) is replaced by DAC_OVERRIDE in the run file, and was kept here. */
    public function test_a_capability_with_a_stand_in_beside_an_allowed_one_is_replaced(): void
    {
        $result = $this->harden("services:\n  db:\n    cap_add: [DAC_READ_SEARCH, CHOWN]\n");

        $this->assertSame(['db: cap_add DAC_READ_SEARCH'], $result['removed']);
        $this->assertSame(['DAC_OVERRIDE', 'CHOWN'], Yaml::parse((string) $result['yaml'])['services']['db']['cap_add']);
    }

    public function test_a_tag_on_the_key_or_the_service_does_not_keep_the_forbidden_entry(): void
    {
        $raw = "services:\n  web:\n    cap_add: !override [SYS_ADMIN, CHOWN]\n  api: !override\n    image: x\n    cap_add: [CHOWN, SYS_PTRACE]\n";

        $result = $this->harden($raw);

        $this->assertSame(['web: cap_add SYS_ADMIN', 'api: cap_add SYS_PTRACE'], $result['removed']);
        $services = Yaml::parse((string) $result['yaml'], Yaml::PARSE_CUSTOM_TAGS)['services'];
        $this->assertSame('override', $services['web']['cap_add']->getTag());
        $this->assertSame(['CHOWN'], $services['web']['cap_add']->getValue());
        $this->assertSame(['image' => 'x', 'cap_add' => ['CHOWN']], $services['api']->getValue());
    }

    /** Only entries that were filtered out count: a single value read back as a list changes nothing. */
    public function test_an_override_with_only_allowed_entries_still_comes_back_byte_for_byte(): void
    {
        $raw = "# kept\nservices:\n  web:\n    cap_add: CHOWN\n    env_file: ok.env\n"
            ."  worker:\n    cap_add: [CHOWN, SETUID]\n    sysctls: [net.ipv4.ping_group_range=0 1]\n    ulimits:\n      nproc: 100\n";

        $this->assertSame(['yaml' => $raw, 'removed' => []], $this->harden($raw));
    }

    /** @return array{yaml: ?string, removed: list<string>} */
    private function harden(string $raw): array
    {
        return ComposeOverride::harden($raw, accountUser: 'acct', projectDir: self::PROJECT);
    }
}
