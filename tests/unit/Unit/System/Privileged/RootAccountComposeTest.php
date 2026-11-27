<?php

namespace Tests\Unit\System\Privileged;

use App\System\Privileged;
use App\System\Privileged\ComposeStack;
use App\System\Privileged\InvalidArgument;
use App\System\Privileged\RootAccountCompose;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RootAccountComposeTest extends TestCase
{
    private const CLIENT = '/usr/local/lib/panelalpha/pa-root';

    private const FILE = '/home/alice/project/docker-compose.yml';

    public function test_every_caller_s_request_is_the_one_the_broker_s_cases_plan(): void
    {
        $cases = json_decode((string) file_get_contents(dirname(__DIR__, 5).AccountComposeBrokerCases::FILE), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(
            array_map(static fn (array $case): array => array_diff_key($case, ['client' => true]), $cases),
            AccountComposeBrokerCases::all()
        );
    }

    public function test_a_request_names_the_account_who_runs_the_client_its_config_and_the_stack_then_the_action_s_values(): void
    {
        $this->assertSame(
            [self::CLIENT, 'account-compose.logs', '--', 'alice', 'root', '/home/alice/.d', '/home/alice/project',
                '1', '/home/alice/project/.env', '1', self::FILE, 'web', '20', 'follow', '10m', ''],
            $this->compose(['/home/alice/project/.env'])->asRoot('/home/alice/.d')->logs('web', 20, true, '10m')
        );
        $this->assertSame(
            [self::CLIENT, 'account-compose.pull', '--', 'alice', '', '', '/home/alice/project', '0', '1', self::FILE, 'missing', 'web', 'db'],
            $this->compose()->pull(['web', 'db'], missingOnly: true)
        );
    }

    public function test_a_railpack_build_names_its_config_directory_frontend_caches_plan_and_image(): void
    {
        $this->assertSame(
            [self::CLIENT, 'account-compose.buildPlan', '--', 'alice', '/home/alice/.r', '/home/alice/project', 'ghcr.io/r/f:latest',
                '1', 'type=registry,ref=cache:5000/c/a:b', '/home/alice/.panelalpha/plan.json', 'panelalpha-alice-app:latest'],
            Privileged::accountCompose('alice')->withDockerConfig('/home/alice/.r')->buildPlan(
                '/home/alice/project', 'ghcr.io/r/f:latest', ['type=registry,ref=cache:5000/c/a:b'], '/home/alice/.panelalpha/plan.json', 'panelalpha-alice-app:latest'
            )
        );
    }

    public function test_a_request_is_told_apart_and_labelled_by_the_compose_command_it_runs(): void
    {
        $this->assertTrue(RootAccountCompose::isRequest($this->compose()->config()));
        $this->assertFalse(RootAccountCompose::isRequest(Privileged::accountContainer('alice')->exec(['true'])));
        $this->assertFalse(RootAccountCompose::isRequest(['docker', 'compose', 'up']));
        $this->assertSame('docker compose up', RootAccountCompose::labelOf($this->compose()->recreate('web')));
        $this->assertSame('docker compose run', RootAccountCompose::labelOf($this->compose()->runService('release')));
        $this->assertSame('docker compose config', RootAccountCompose::labelOf($this->compose()->services()));
        $this->assertSame('docker buildx build', RootAccountCompose::labelOf(
            Privileged::accountCompose('alice')->buildPlan('/home/alice/project', 'f:latest', [], '/home/alice/p.json', 'i:latest')
        ));
    }

    /** @return iterable<string, array{\Closure(): mixed}> */
    public static function refused(): iterable
    {
        $c = static fn (array $files = [self::FILE]): RootAccountCompose => Privileged::accountCompose('alice', new ComposeStack('/home/alice/project', [], $files));
        $plan = static fn (array $cache = [], string $image = 'i:latest') => Privileged::accountCompose('alice')->buildPlan('/home/alice/project', 'f:latest', $cache, '/home/alice/p.json', $image);

        yield 'username that is a path' => [fn () => Privileged::accountCompose('../bob', new ComposeStack('/home/bob', [], [self::FILE]))->stop()];
        yield 'no stack' => [fn () => Privileged::accountCompose('alice')->stop()];
        yield 'no compose file' => [fn () => $c([])->stop()];
        yield 'relative compose file' => [fn () => $c(['docker-compose.yml'])->stop()];
        yield 'compose file climbing out' => [fn () => $c(['/home/alice/../bob/docker-compose.yml'])->stop()];
        yield 'relative project directory' => [fn () => Privileged::accountCompose('alice', new ComposeStack('project', [], [self::FILE]))->stop()];
        yield 'env file over two lines' => [fn () => Privileged::accountCompose('alice', new ComposeStack('/home/alice/project', ["/home/alice/.env\n"], [self::FILE]))->stop()];
        yield 'relative docker config' => [fn () => $c()->asRoot('.docker')->up()];
        yield 'service that is an option' => [fn () => $c()->stop('--timeout=0')];
        yield 'recreate of nothing' => [fn () => $c()->recreate()];
        yield 'recreate of an option' => [fn () => $c()->recreate('web', '-d')];
        yield 'pull of an option' => [fn () => $c()->pull(['--ignore-pull-failures'])];
        yield 'build of an option' => [fn () => $c()->build('--no-cache')];
        yield 'run of an option' => [fn () => $c()->runService('-v')];
        yield 'second copy under an option' => [fn () => $c()->upBeside('/home/alice/n.yml', '-p', 'web')];
        yield 'second copy override relative' => [fn () => $c()->upBeside('n.yml', 'next', 'web')];
        yield 'logs of an option' => [fn () => $c()->logs('-f', 10)];
        yield 'logs of a negative count' => [fn () => $c()->logs('web', -1)];
        yield 'logs since over two lines' => [fn () => $c()->logs('web', 10, false, "10m\n--follow")];
        yield 'log tail of a negative count' => [fn () => $c()->logTail(-5)];
        yield 'cache that is no registry' => [fn () => $plan(['type=local,src=/'])];
        yield 'cache of an option' => [fn () => $plan(['type=registry,ref=-x'])];
        yield 'image that is an option' => [fn () => $plan([], '--push')];
    }

    /** @param  \Closure(): mixed  $build */
    #[DataProvider('refused')]
    public function test_a_value_the_broker_would_refuse_is_refused_before_it_is_asked(\Closure $build): void
    {
        $this->expectException(InvalidArgument::class);

        $build();
    }

    /** @param  list<string>  $envFiles */
    private function compose(array $envFiles = []): RootAccountCompose
    {
        return Privileged::accountCompose('alice', new ComposeStack('/home/alice/project', $envFiles, [self::FILE]));
    }
}
