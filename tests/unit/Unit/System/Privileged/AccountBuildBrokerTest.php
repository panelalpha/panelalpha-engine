<?php

namespace Tests\Unit\System\Privileged;

use App\System\Privileged;
use App\System\Privileged\BuildContainer;
use App\System\Privileged\InvalidArgument;
use App\System\Privileged\RootAccountDocker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccountBuildBrokerTest extends TestCase
{
    private const CLIENT = '/usr/local/lib/panelalpha/pa-root';

    public function test_a_build_carries_its_container_as_counted_lists(): void
    {
        $build = new BuildContainer('2g', ['/app' => '/home/a/project'], '/app', ['CI' => 'true'], 'node:22');

        $this->assertSame(
            [self::CLIENT, 'account-docker.build', '--', 'alice', '0', '2g', '1', '/home/a/project', '/app', 'rw', '/app', '1', 'CI', 'true', 'node:22',
                '1', 'sh', '-c', "npm ci\nnpm run build"],
            Privileged::accountDocker('alice')->build($build, ['sh'], ['-c', "npm ci\nnpm run build"])
        );
    }

    public function test_a_step_label_goes_first_among_a_builds_labels(): void
    {
        $build = Privileged::accountDocker('alice')->build(new BuildContainer('2g', ['/app' => '/home/a/project'], '/app', [], 'php:8.3'), [], ['true']);

        $this->assertTrue(RootAccountDocker::isBuildRequest($build));
        $this->assertSame(
            [self::CLIENT, 'account-docker.build', '--', 'alice', '2', 'b', '2', 'a', '1', '2g', '1', '/home/a/project', '/app', 'rw', '/app', '0', 'php:8.3', '0', 'true'],
            RootAccountDocker::withBuildLabel(RootAccountDocker::withBuildLabel($build, 'a', '1'), 'b', '2')
        );
        $this->assertFalse(RootAccountDocker::isBuildRequest(Privileged::accountDocker('alice')->ping()));
    }

    public function test_a_label_is_added_only_to_a_build(): void
    {
        $this->expectException(InvalidArgument::class);

        RootAccountDocker::withBuildLabel(Privileged::accountDocker('alice')->ping(), 'a', 'b');
    }

    /** @return iterable<string, array{callable(RootAccountDocker): mixed}> */
    public static function refusedBuilds(): iterable
    {
        $build = static fn (array $overrides): BuildContainer => new BuildContainer(...[
            'memory' => '2048m', 'mounts' => ['/app' => '/home/alice/project'], 'workdir' => '/app', 'environment' => [], 'image' => 'node:22', ...$overrides,
        ]);
        yield 'image that is an option' => [fn (RootAccountDocker $d) => $d->build($build(['image' => '--privileged']), [], ['true'])];
        yield 'memory that is an option' => [fn (RootAccountDocker $d) => $d->build($build(['memory' => '--privileged']), [], ['true'])];
        yield 'mount climbing out' => [fn (RootAccountDocker $d) => $d->build($build(['mounts' => ['/app' => '/home/alice/../bob']]), [], ['true'])];
        yield 'mount with a colon' => [fn (RootAccountDocker $d) => $d->build($build(['mounts' => ['/app' => '/home/a:/etc']]), [], ['true'])];
        yield 'relative mount target' => [fn (RootAccountDocker $d) => $d->build($build(['mounts' => ['app' => '/home/alice']]), [], ['true'])];
        yield 'relative workdir' => [fn (RootAccountDocker $d) => $d->build($build(['workdir' => 'app']), [], ['true'])];
        yield 'variable name that is an option' => [fn (RootAccountDocker $d) => $d->build($build(['environment' => ['-e' => 'x']]), [], ['true'])];
        yield 'nothing to run' => [fn (RootAccountDocker $d) => $d->build($build([]), ['sh'], [])];
        yield 'command with a nul' => [fn (RootAccountDocker $d) => $d->build($build([]), ['sh'], ['-c', "hugo\0"])];
    }

    /** @param  callable(RootAccountDocker): mixed  $build */
    #[DataProvider('refusedBuilds')]
    public function test_a_build_value_the_command_could_misread_is_refused_before_the_broker_is_asked(callable $build): void
    {
        $this->expectException(InvalidArgument::class);

        $build(Privileged::accountDocker('alice'));
    }
}
