<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\MountSourcePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The bind rule on its own, without a checkout on disk, so the symlink check does not run. */
class MountSourcePolicyTest extends TestCase
{
    private const USER = 'shop';

    private const PROJECT_DIR = '/var/lib/panelalpha/projects/shop/project';

    /** @return array<string, array{mixed}> */
    public static function forbidden(): array
    {
        return [
            'the docker socket' => ['/var/run/docker.sock:/var/run/docker.sock'],
            'the socket directory' => ['/var/run:/var/run'],
            'the short run path' => ['/run:/run'],
            'the host root' => ['/:/host'],
            'a path outside the checkout' => ['/etc:/etc'],
            'the account home' => ['/home/shop:/data'],
            'a path that climbs out through dots' => ['/home/shop/project/../docker:/data'],
            'root home by tilde' => ['~/.ssh:/ssh'],
            'home by variable' => ['$HOME/.ssh:/ssh'],
            'a relative path out of the checkout' => ['../docker:/data'],
            'a long form with the socket as source' => [['type' => 'bind', 'source' => '/var/run/docker.sock', 'target' => '/s']],
            'a long form with the socket as target' => [['type' => 'bind', 'source' => './s', 'target' => '/var/run/docker.sock']],
            'a long form bind of a bare outside path' => [['type' => 'bind', 'source' => '/etc', 'target' => '/etc']],
            'a Windows drive path' => ['C:\\data:/data'],
            'a long form whose type is a variable' => [['type' => '${KIND:-bind}', 'source' => 'x/../../docker', 'target' => '/x']],
            'a long form without a type' => [['source' => 'x/../../docker', 'target' => '/x']],
            'a volume named as a path' => [['type' => 'volume', 'source' => 'x/../../docker', 'target' => '/x']],
            'a bind that takes the source of the mount below it' => [['type' => 'bind', 'target' => '/x']],
            'a bind whose variable is a path without a dot' => [['type' => 'bind', 'source' => '${DIR:-x/../../docker}', 'target' => '/x']],
        ];
    }

    /** @return array<string, array{mixed}> */
    public static function allowed(): array
    {
        return [
            'a named volume' => ['pgdata:/var/lib/postgresql/data'],
            'an anonymous volume' => ['/var/lib/mysql'],
            'a path in the checkout' => ['./data:/data'],
            'a bare name in a long form bind' => [['type' => 'bind', 'source' => 'data', 'target' => '/data']],
            'the panelalpha directory' => ['./.panelalpha/config:/config'],
            'the account panelalpha directory' => ['/home/shop/.panelalpha/config:/config'],
            'a path under the checkout in the account' => ['/home/shop/project/app:/app'],
            'a dotted path that stays in the checkout' => ['./a/../b:/b'],
            'a named volume in the long form' => [['type' => 'volume', 'source' => 'pgdata', 'target' => '/data']],
            'a named volume by variable' => [['type' => 'volume', 'source' => '${VOLUME:-pgdata}', 'target' => '/data']],
            'a tmpfs' => [['type' => 'tmpfs', 'target' => '/tmp']],
            'an image' => [['type' => 'image', 'source' => 'ghcr.io/acme/assets:1', 'target' => '/assets']],
            'a bind by variable without a dot' => [['type' => 'bind', 'source' => '${DIR:-data}', 'target' => '/data']],
            'a mount whose type is a variable, in the checkout' => [['type' => '${KIND:-bind}', 'source' => 'data', 'target' => '/data']],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_compose_mount_that_reaches_outside_the_account_tree_is_forbidden(mixed $volume): void
    {
        $this->assertTrue(MountSourcePolicy::isForbiddenMount($volume, [], self::USER, self::PROJECT_DIR));
    }

    #[DataProvider('allowed')]
    public function test_compose_mount_inside_the_checkout_or_a_named_volume_is_allowed(mixed $volume): void
    {
        $this->assertFalse(MountSourcePolicy::isForbiddenMount($volume, [], self::USER, self::PROJECT_DIR));
    }

    public function test_interpolated_source_is_checked_for_every_value_it_can_take(): void
    {
        $this->assertFalse(MountSourcePolicy::isForbiddenPathIn('${DATA_DIR:-./data}', [], self::USER, self::PROJECT_DIR));
        $this->assertTrue(MountSourcePolicy::isForbiddenPathIn('${DATA_DIR:-/var/run}', [], self::USER, self::PROJECT_DIR));
        $this->assertTrue(MountSourcePolicy::isForbiddenPathIn('${DATA_DIR}', ['DATA_DIR' => ['./data', '/etc']], self::USER, self::PROJECT_DIR));
    }

    public function test_a_staged_checkout_may_bind_what_it_becomes_once_it_is_in_place(): void
    {
        $staged = '/home/shop/.incoming/project';
        $env = ['PWD' => [$staged]];
        foreach ([
            '${PWD}/data:/data',
            './data:/data',
            '../.panelalpha/data:/data',
            '${PWD}/../.panelalpha/data:/data',
            '/home/shop/project/data:/data',
            '/home/shop/.panelalpha/data:/data',
        ] as $volume) {
            $this->assertFalse(MountSourcePolicy::isForbiddenMount($volume, $env, self::USER, $staged), $volume);
        }
        foreach ([
            '/home/shop/.incoming:/data',
            '/home/shop/docker:/data',
            '/home/shop/.incoming/docker:/data',
            '/home/shop/project/../docker:/data',
            '/home/other/project/data:/data',
            '/home/.incoming/project/data:/data',
            '${PWD}/../../docker:/data',
        ] as $volume) {
            $this->assertTrue(MountSourcePolicy::isForbiddenMount($volume, $env, self::USER, $staged), $volume);
        }
    }

    public function test_the_staged_tree_is_no_source_of_the_live_checkout(): void
    {
        $this->assertTrue(MountSourcePolicy::isForbiddenMount('/home/shop/.incoming/project/data:/data', [], self::USER, '/home/shop/project'));
    }

    public function test_source_without_a_leading_dot_is_read_as_a_path(): void
    {
        $this->assertSame('./data', MountSourcePolicy::asPath('data'));
        $this->assertSame('/abs', MountSourcePolicy::asPath(' /abs '));
        $this->assertSame('~/x', MountSourcePolicy::asPath('~/x'));
        $this->assertSame('', MountSourcePolicy::asPath('  '));
    }
}
