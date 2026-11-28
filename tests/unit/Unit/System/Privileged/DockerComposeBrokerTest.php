<?php

namespace Tests\Unit\System\Privileged;

use App\System\Privileged;
use App\System\Privileged\BuildCommands;
use App\System\Privileged\BuildContainer;
use App\System\Privileged\BuildStep;
use App\System\Privileged\InvalidArgument;
use App\System\Privileged\PhpBuildSteps;
use App\System\Privileged\RootCompose;
use App\System\Privileged\RootDocker;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DockerComposeBrokerTest extends TestCase
{
    private const CLIENT = '/usr/local/lib/panelalpha/pa-root';

    private const ACCOUNT_FILE = '/opt/panelalpha/shared-hosting/users/alice/docker-compose.yml';

    public function test_the_cases_the_broker_is_checked_against_are_the_gateways_own(): void
    {
        $file = (string) file_get_contents(dirname(__DIR__, 5).DockerBrokerCases::FILE);

        $cases = json_decode($file, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(array_map(static fn (array $case): array => array_diff_key($case, ['sudo' => true]), $cases), DockerBrokerCases::all());
    }

    public function test_every_case_asks_the_broker_and_none_runs_sudo(): void
    {
        foreach (DockerBrokerCases::all() as $case) {
            $this->assertSame(self::CLIENT, $case['broker'][0], $case['name']);
            $this->assertNotContains('sudo', $case['broker'], $case['name']);
        }
    }

    public function test_a_cpu_limit_reaches_docker_as_a_plain_decimal(): void
    {
        $this->assertSame([self::CLIENT, 'docker.limitCpu', '--', 'alice', '3'], Privileged::docker()->limitCpu('alice', 3.0));
        $this->assertSame([self::CLIENT, 'docker.limitCpu', '--', 'alice', '1.5'], Privileged::docker()->limitCpu('alice', 1.5));
        $this->assertSame([self::CLIENT, 'docker.limitCpu', '--', 'alice', '64'], Privileged::docker()->limitCpu('alice', 64));
        $this->assertSame([self::CLIENT, 'docker.limitCpu', '--', 'alice', '0.000001'], Privileged::docker()->limitCpu('alice', 0.000001));
    }

    public function test_a_build_carries_its_container_as_counted_lists(): void
    {
        $build = new BuildContainer('1001:1001', '2g', null, ['/app' => '/home/a/project'], [], '/app', ['CI' => 'true'], 'node:22');

        $this->assertSame(
            [self::CLIENT, 'docker.nodeBuild', '--', '0', '1001:1001', '2g', '', '1', '/app', '/home/a/project', '0', '/app', '1', 'CI', 'true', 'node:22',
                '', '', '', '', '1', 'command', '', 'npm ci', '1', 'command', '', 'npm run build'],
            Privileged::docker()->nodeBuild($build, self::commands('npm ci', 'npm run build'))
        );
    }

    /** What core wrote around the commands travels as the options the broker writes it for, the commands as given. */
    public function test_a_node_build_sends_its_options_and_steps_not_their_shell(): void
    {
        $build = new BuildContainer('1001:1001', '2g', null, ['/app' => '/home/a/project'], [], '/app', [], 'node:22');
        $commands = new BuildCommands('pnpm@9.15.0', true, false, true, [BuildStep::keepingLockfiles('pnpm install --no-frozen-lockfile')], [
            BuildStep::command('pnpm run build'), BuildStep::command('pnpm run docs')->optional(),
        ]);

        $this->assertSame(
            ['pnpm@9.15.0', 'ci-install-env', '', 'legacy-openssl', '1', 'keep-lockfiles', '', 'pnpm install --no-frozen-lockfile',
                '2', 'command', '', 'pnpm run build', 'command', 'optional', 'pnpm run docs'],
            array_slice(Privileged::docker()->nodeBuild($build, $commands), 14)
        );
        $go = new BuildCommands('enable', false, true, false, [], [BuildStep::go('app', './cmd/api', true, ['cmd/api', 'cmd/worker'])]);
        $this->assertSame(
            ['enable', '', 'ignore-yarn-path', '0', '1', 'go', '', 'app', './cmd/api', 'cgo', '2', 'cmd/api', 'cmd/worker'],
            array_slice(Privileged::docker()->commandBuild($build, $go), 14)
        );
        $resolved = new BuildCommands('', false, false, false, [BuildStep::python('uv', 'server'), BuildStep::rustPackages()], [
            BuildStep::cargoLocked(), BuildStep::gradleWrapper(), BuildStep::javaArtifact()->optional(),
        ]);
        $this->assertSame(
            ['', '', '', '2', 'python', '', 'uv', 'server', '', '', 'rust-packages', '', '3', 'cargo-locked', '', 'gradle-wrapper', '', 'java-artifact', 'optional'],
            array_slice(Privileged::docker()->commandBuild($build, $resolved), 14)
        );
    }

    public function test_a_php_build_sends_its_flags_directories_and_commands_not_a_script(): void
    {
        $build = new BuildContainer('1001:1001', '2g', null, ['/app' => '/home/a/project'], [], '/app', [], 'php:8.3');
        $steps = new PhpBuildSteps([BuildStep::command('composer install')], [
            BuildStep::command('php compile.php'), BuildStep::publish(['vendor:publish --tag=laravel-assets --force', 'filament:assets'])->optional(),
        ], true, '8.3', true, false, true, false, ['legacy', 'src/Old']);

        $this->assertSame(
            ['composer', '8.3', 'lock-contradicted', '', 'mirrored-lock', '', '2', 'legacy', 'src/Old', '1', 'command', '', 'composer install',
                '2', 'command', '', 'php compile.php', 'publish', 'optional', '2', 'vendor:publish --tag=laravel-assets --force', 'filament:assets'],
            array_slice(Privileged::docker()->phpBuild($build, $steps), 14)
        );
        $this->assertSame([''], array_slice(Privileged::docker()->composerInstall($build, ''), 14));
        $this->assertSame(['verify'], array_slice(Privileged::docker()->rustLibraries($build, 'verify'), 14));
    }

    public function test_a_step_label_goes_first_among_a_runs_labels(): void
    {
        $docker = Privileged::docker();
        $run = $docker->readFileFromImage('php:8.3', '/etc/passwd');

        $this->assertTrue($docker->isRun($run));
        $this->assertSame(
            [self::CLIENT, 'docker.readFileFromImage', '--', '2', 'b', '2', 'a', '1', 'php:8.3', '/etc/passwd'],
            $docker->withRunLabel($docker->withRunLabel($run, 'a', '1'), 'b', '2')
        );
        $this->assertFalse($docker->isRun($docker->info()));
    }

    public function test_a_label_or_variable_is_added_only_to_a_run_or_an_exec(): void
    {
        $this->expectException(InvalidArgument::class);

        Privileged::docker()->withRunLabel(Privileged::docker()->info(), 'a', 'b');
    }

    public function test_a_broker_request_on_the_host_asks_the_broker_to_enter_its_namespaces(): void
    {
        $restart = Privileged::compose('/opt/panelalpha/shared-hosting/docker-compose.yml')->restart('sites-http');

        $this->assertSame([self::CLIENT, '--host', ...array_slice($restart, 1)], Privileged::onHost($restart));
        $this->assertSame(Privileged::onHost($restart), Privileged::onHost(Privileged::onHost($restart)));
    }

    public function test_a_request_with_a_terminal_never_moves_into_the_hosts_namespaces(): void
    {
        $this->expectException(InvalidArgument::class);

        Privileged::onHost(Privileged::compose(self::ACCOUNT_FILE)->attach('php'));
    }

    public function test_the_ftp_password_travels_in_the_environment_never_in_the_request(): void
    {
        $this->assertSame(
            [self::CLIENT, '--env', 'PA_FTP_PASSWORD', 'compose.ftpSetPassword', '--', '/e/docker-compose.yml', 'web@example.com'],
            Privileged::engineServices('/e/docker-compose.yml')->ftpSetPassword('web@example.com')
        );
    }

    public function test_the_litespeed_password_travels_in_the_environment_never_in_the_request(): void
    {
        $this->assertSame(
            [self::CLIENT, '--env', 'PA_LITESPEED_ADMIN_PASSWORD', 'compose.litespeedResetAdminPassword', '--', '/e/docker-compose.yml'],
            Privileged::engineServices('/e/docker-compose.yml')->litespeedResetAdminPassword()
        );
    }

    public function test_an_ftp_account_with_roots_id_is_refused(): void
    {
        $refused = 0;
        foreach ([[0, 1001], [1001, 0], [-1, 1001]] as [$uid, $gid]) {
            try {
                Privileged::engineServices('/e/docker-compose.yml')->ftpAddUser('web@example.com', $uid, $gid, '/home/ftpuser/a', '');
            } catch (InvalidArgument) {
                $refused++;
            }
        }

        $this->assertSame(3, $refused);
    }

    public function test_an_attach_asks_the_broker_for_a_terminal_and_sends_no_command(): void
    {
        $this->assertSame(
            [self::CLIENT, '--pty', 'compose.attach', '--', self::ACCOUNT_FILE, '1', 'ADMIN_PASS', "s3 cr'3t", '', '', 'dind'],
            Privileged::compose(self::ACCOUNT_FILE)->attach('dind', ['ADMIN_PASS' => "s3 cr'3t"])
        );
        $this->assertSame(
            [self::CLIENT, '--pty', 'compose.attach', '--', self::ACCOUNT_FILE, '0', 'root', '/home/u/project', 'php'],
            Privileged::compose(self::ACCOUNT_FILE)->attach('php', user: 'root', workDir: '/home/u/project')
        );
    }

    private static function commands(string $install, string $build): BuildCommands
    {
        return new BuildCommands('', false, false, false, $install === '' ? [] : [BuildStep::command($install)], $build === '' ? [] : [BuildStep::command($build)]);
    }

    /** @return iterable<string, array{callable(RootDocker): mixed}> */
    public static function refusedDocker(): iterable
    {
        $build = static fn (array $overrides): BuildContainer => new BuildContainer(...[
            'user' => '1001:1001', 'memory' => '2048m', 'network' => null, 'mounts' => ['/app' => '/home/alice/project'],
            'readOnlyMounts' => [], 'workdir' => '/app', 'environment' => [], 'image' => 'node:22', ...$overrides,
        ]);
        $steps = new PhpBuildSteps([], [], true, '8.3', false, false, false, false, []);
        $commands = static fn (string $install, string $build): BuildCommands => self::commands($install, $build);

        yield 'container name that is an option' => [fn (RootDocker $d) => $d->containerNamedWithLabel('-a', 'wd', '/x')];
        yield 'named container that is a pattern' => [fn (RootDocker $d) => $d->containerNamed('a|b')];
        yield 'label with a quote' => [fn (RootDocker $d) => $d->containersLabelled('wd"}}{{.ID')];
        yield 'label value with a line break' => [fn (RootDocker $d) => $d->containerNamedWithLabel('acct', 'wd', "/x\n")];
        yield 'running label that is an option' => [fn (RootDocker $d) => $d->runningContainerIdsLabelled('-q')];
        yield 'stopped label with a space' => [fn (RootDocker $d) => $d->stoppedContainerIdsLabelled('a b')];
        yield 'inspect format that is an option' => [fn (RootDocker $d) => $d->inspect('--help', 'a')];
        yield 'inspected container with a semicolon' => [fn (RootDocker $d) => $d->inspect('{{.Name}}', 'a;id')];
        yield 'running check of an option' => [fn (RootDocker $d) => $d->isRunning('--size')];
        yield 'start time of an option' => [fn (RootDocker $d) => $d->startedAt('-s')];
        yield 'environment of an option' => [fn (RootDocker $d) => $d->runningEnvironment('--type=image')];
        yield 'memory of an option' => [fn (RootDocker $d) => $d->limitMemory('--cpus=8', 512)];
        yield 'no memory' => [fn (RootDocker $d) => $d->limitMemory('acct', 0)];
        yield 'cpu of an option' => [fn (RootDocker $d) => $d->limitCpu('--cpus=8', 1.5)];
        yield 'a negative cpu' => [fn (RootDocker $d) => $d->limitCpu('acct', -1)];
        yield 'no cpu, which docker reads as no change' => [fn (RootDocker $d) => $d->limitCpu('acct', 0)];
        yield 'a cpu too small to write' => [fn (RootDocker $d) => $d->limitCpu('acct', 0.0000001)];
        yield 'an infinite cpu' => [fn (RootDocker $d) => $d->limitCpu('acct', INF)];
        yield 'build cache unused for negative seconds' => [fn (RootDocker $d) => $d->pruneBuildCacheUnusedFor(-5)];
        yield 'build cache above negative bytes' => [fn (RootDocker $d) => $d->pruneBuildCacheAbove(-1)];
        yield 'build cache until negative bytes free' => [fn (RootDocker $d) => $d->pruneBuildCacheUntilFree(-1)];
        yield 'restart of an option' => [fn (RootDocker $d) => $d->restart('-t')];
        yield 'removal of an option' => [fn (RootDocker $d) => $d->forceRemoveContainer('-v')];
        yield 'removal of containers with an option' => [fn (RootDocker $d) => $d->forceRemoveContainers('0a1b2c', '-v')];
        yield 'networks of an option' => [fn (RootDocker $d) => $d->containerNetworks('--size')];
        yield 'cpu of a name with a space' => [fn (RootDocker $d) => $d->cpuPercents('a b')];
        yield 'label value that is an option' => [fn (RootDocker $d) => $d->runningContainerIdsWithLabel('panelalpha.step', '-a')];
        yield 'label name with a space' => [fn (RootDocker $d) => $d->runningContainerIdsWithLabel('a b', 'x')];
        yield 'subnets of an option' => [fn (RootDocker $d) => $d->networkSubnetsAndGateways('--verbose')];
        yield 'label on a command that is no run' => [fn (RootDocker $d) => $d->withRunLabel(['docker', 'run', 'x'], 'panelalpha.step', 'a')];
        yield 'run label value that is an option' => [fn (RootDocker $d) => $d->withRunLabel($d->readFileFromImage('nginx:1', '/etc/x'), 'panelalpha.step', '-a')];
        yield 'network id of an option' => [fn (RootDocker $d) => $d->networkId('-f')];
        yield 'bridge name with a space' => [fn (RootDocker $d) => $d->createBridgeNetwork('pa', 'br x', 'build')];
        yield 'network role that is an option' => [fn (RootDocker $d) => $d->createBridgeNetwork('pa', 'br0', '--internal')];
        yield 'network that is an option' => [fn (RootDocker $d) => $d->createBridgeNetwork('--internal', 'br0', 'build')];
        yield 'connected container that is an option' => [fn (RootDocker $d) => $d->connectNetwork('pash', '--alias=x')];
        yield 'disconnected network with a semicolon' => [fn (RootDocker $d) => $d->disconnectNetwork('pash;id', 'acct')];
        yield 'pull of an option' => [fn (RootDocker $d) => $d->pull('--all-tags')];
        yield 'manifest of an image with a space' => [fn (RootDocker $d) => $d->inspectManifest('nginx latest')];
        yield 'image inspect of an option' => [fn (RootDocker $d) => $d->inspectImage('--all')];
        yield 'image id of an option' => [fn (RootDocker $d) => $d->imageId('-f')];
        yield 'exposed ports of uppercase' => [fn (RootDocker $d) => $d->imageExposedPorts('Nginx:1')];
        yield 'tag time of an option' => [fn (RootDocker $d) => $d->imagesLastTagTime('a:1', '--size')];
        yield 'removal of an image option' => [fn (RootDocker $d) => $d->removeImages('--force')];
        yield 'forced removal of a quote' => [fn (RootDocker $d) => $d->forceRemoveImages("a'b")];
        yield 'build tag that is an option' => [fn (RootDocker $d) => $d->buildOperatorImage('--network=host', [], false)];
        yield 'build arg name with a space' => [fn (RootDocker $d) => $d->buildOperatorImage('reg/x:1', ['A B' => '1'], false)];
        yield 'node build image that is an option' => [fn (RootDocker $d) => $d->nodeBuild($build(['image' => '--privileged']), $commands('', 'true'))];
        yield 'node build user with a space' => [fn (RootDocker $d) => $d->nodeBuild($build(['user' => 'root root']), $commands('', 'true'))];
        yield 'node build memory that is an option' => [fn (RootDocker $d) => $d->nodeBuild($build(['memory' => '--privileged']), $commands('', 'true'))];
        yield 'node build network that is an option' => [fn (RootDocker $d) => $d->nodeBuild($build(['network' => '--privileged']), $commands('', 'true'))];
        yield 'php build mount climbing out' => [fn (RootDocker $d) => $d->phpBuild($build(['mounts' => ['/app' => '/home/alice/../bob']]), $steps)];
        yield 'php build mount with a colon' => [fn (RootDocker $d) => $d->phpBuild($build(['mounts' => ['/app' => '/home/a:/etc']]), $steps)];
        yield 'php build relative target' => [fn (RootDocker $d) => $d->phpBuild($build(['mounts' => ['app' => '/home/alice']]), $steps)];
        yield 'composer read-only mount relative' => [fn (RootDocker $d) => $d->composerInstall($build(['readOnlyMounts' => ['/x' => 'etc']]), '8.3')];
        yield 'composer workdir relative' => [fn (RootDocker $d) => $d->composerInstall($build(['workdir' => 'app']), '8.3')];
        yield 'composer variable name that is an option' => [fn (RootDocker $d) => $d->composerInstall($build(['environment' => ['-e' => 'x']]), '8.3')];
        yield 'node build install that is an option' => [fn (RootDocker $d) => $d->nodeBuild($build([]), $commands('--privileged', 'true'))];
        yield 'node build command with a line break' => [fn (RootDocker $d) => $d->nodeBuild($build([]), $commands('npm ci', "npm run build\nid"))];
        yield 'command build install with a carriage return' => [fn (RootDocker $d) => $d->commandBuild($build([]), $commands("pip install\rid", 'true'))];
        yield 'site build command with a nul' => [fn (RootDocker $d) => $d->siteBuild($build([]), $commands('true', "hugo\0"))];
        yield 'corepack that is no pnpm release' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('pnpm@latest', false, false, false, [], []))];
        yield 'corepack with a command' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('pnpm@9 && id', false, false, false, [], []))];
        yield 'command build that keeps lockfiles' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::keepingLockfiles('npm install')], []))];
        yield 'site build that keeps lockfiles' => [fn (RootDocker $d) => $d->siteBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::keepingLockfiles('npm install')], []))];
        yield 'node build building with kept lockfiles' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::keepingLockfiles('npm install')]))];
        yield 'kept lockfiles around a quote' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::keepingLockfiles("npm install --registry='https://r.example'")], []))];
        yield 'kept lockfiles with a line break' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::keepingLockfiles("npm install\nid")], []))];
        yield 'site build with legacy OpenSSL' => [fn (RootDocker $d) => $d->siteBuild($build([]), $commands('', 'hugo')->withLegacyOpenssl())];
        yield 'node build with a Go step' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::go('app', '.', false, [])]))];
        yield 'site build with a publish step' => [fn (RootDocker $d) => $d->siteBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::publish(['filament:assets'])]))];
        yield 'command build installing with a Go step' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::go('app', '.', false, [])], []))];
        yield 'Go output climbing out' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::go('../app', '.', false, [])]))];
        yield 'Go package outside the module' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::go('app', './../etc', false, [])]))];
        yield 'Go package with a command' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::go('app', './cmd/api;id', false, [])]))];
        yield 'Go package directory with a quote' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::go('app', './cmd/a', false, ["it's"])]))];
        yield 'Python install it does not know' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('pip')], []))];
        yield 'uv group with a command' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('uv', 'server;id')], []))];
        yield 'uv group that is an option' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('uv', '-x')], []))];
        yield 'uv group on a requirements install' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('requirements', 'server')], []))];
        yield 'uv project on a poetry install' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('poetry', '', false, true)], []))];
        yield 'uv group and every group' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('uv', 'server', true)], []))];
        yield 'command build building with a Python step' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::python('venv')]))];
        yield 'command build building with the Rust packages' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::rustPackages()]))];
        yield 'command build installing with the locked cargo build' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::cargoLocked()], []))];
        yield 'command build installing with the Java artifact check' => [fn (RootDocker $d) => $d->commandBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::javaArtifact()], []))];
        yield 'node build with the Gradle wrapper' => [fn (RootDocker $d) => $d->nodeBuild($build([]), new BuildCommands('', false, false, false, [], [BuildStep::gradleWrapper()]))];
        yield 'site build installing with a Python step' => [fn (RootDocker $d) => $d->siteBuild($build([]), new BuildCommands('', false, false, false, [BuildStep::python('requirements')], []))];
        yield 'php build with the Rust packages' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([BuildStep::rustPackages()], [], true, '8.3', false, false, false, false, []))];
        yield 'php build command with a line break' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([BuildStep::command("composer install\nid")], [], true, '8.3', false, false, false, false, []))];
        yield 'php build installing with a publish step' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([BuildStep::publish(['filament:assets'])], [], true, '8.3', false, false, false, false, []))];
        yield 'php build with a Go step' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [BuildStep::go('app', '.', false, [])], true, '8.3', false, false, false, false, []))];
        yield 'artisan publish of another command' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [BuildStep::publish(['migrate --force'])], true, '8.3', false, false, false, false, []))];
        yield 'artisan publish with a quote' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [BuildStep::publish(["vendor:publish --tag='x'"])], true, '8.3', false, false, false, false, []))];
        yield 'artisan publish with a command' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [BuildStep::publish(['vendor:publish --tag=x;id'])], true, '8.3', false, false, false, false, []))];
        yield 'artisan publish with an empty word' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [BuildStep::publish(['vendor:publish  --tag=x'])], true, '8.3', false, false, false, false, []))];
        yield 'php build minor that is not one' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [], true, '8.3.1', false, false, false, false, []))];
        yield 'php build classmap climbing out' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [], true, '8.3', false, false, false, false, ['../etc']))];
        yield 'php build classmap with a quote' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [], true, '8.3', false, false, false, false, ["it's"]))];
        yield 'php build classmap file' => [fn (RootDocker $d) => $d->phpBuild($build([]), new PhpBuildSteps([], [], true, '8.3', false, false, false, false, ['lib/a.php']))];
        yield 'composer minor with a command' => [fn (RootDocker $d) => $d->composerInstall($build([]), '8.3; id')];
        yield 'rust library step it does not know' => [fn (RootDocker $d) => $d->rustLibraries($build([]), 'rm -rf /')];
        yield 'read from an image option' => [fn (RootDocker $d) => $d->readFileFromImage('--privileged', '/etc/passwd')];
        yield 'read a relative path' => [fn (RootDocker $d) => $d->readFileFromImage('nginx:1', 'etc/passwd')];
        yield 'serial file with a colon' => [fn (RootDocker $d) => $d->checkLiteSpeedSerial('/opt/x:/etc/shadow')];
        yield 'garbage-collect in an option' => [fn (RootDocker $d) => $d->registryGarbageCollect('-u', '/etc/c.yml')];
        yield 'garbage-collect config relative' => [fn (RootDocker $d) => $d->registryGarbageCollect('writer', 'c.yml')];
        yield 'tag links under ..' => [fn (RootDocker $d) => $d->registryTagLinks('writer', '/var/lib/../../etc')];
        yield 'storage size in an option' => [fn (RootDocker $d) => $d->registryStorageKilobytes('--privileged')];
        yield 'wipe in a name with a semicolon' => [fn (RootDocker $d) => $d->wipeRegistryStorage('proxy;id')];
    }

    /** @param  callable(RootDocker): mixed  $build */
    #[DataProvider('refusedDocker')]
    public function test_a_docker_value_the_command_could_misread_is_refused_before_the_broker_is_asked(callable $build): void
    {
        $this->expectException(InvalidArgument::class);

        $build(Privileged::docker());
    }

    /** @return iterable<string, array{string, callable(RootCompose): mixed}> */
    public static function refusedCompose(): iterable
    {
        $file = '/opt/engine/docker-compose.yml';

        yield 'relative compose file' => ['docker-compose.yml', fn (RootCompose $c) => $c->up()];
        yield 'compose file climbing out' => ['/opt/engine/../../etc/x.yml', fn (RootCompose $c) => $c->down()];
        yield 'restart of an option' => [$file, fn (RootCompose $c) => $c->restart('--timeout=0')];
        yield 'containers of a service with a space' => [$file, fn (RootCompose $c) => $c->serviceContainers('a b')];
        yield 'cpu of a service that is an option' => [$file, fn (RootCompose $c) => $c->cpuPercent('--all')];
        yield 'attach variable name with a space' => [$file, fn (RootCompose $c) => $c->attach('php', ['A B' => 'x'])];
        yield 'attach variable value over two lines' => [$file, fn (RootCompose $c) => $c->attach('php', ['A' => "x\ny"])];
        yield 'attach user with a space' => [$file, fn (RootCompose $c) => $c->attach('php', user: 'root root')];
        yield 'attach user that is an option' => [$file, fn (RootCompose $c) => $c->attach('php', user: '-u0')];
        yield 'attach workdir relative' => [$file, fn (RootCompose $c) => $c->attach('php', workDir: 'home/u')];
        yield 'attach workdir climbing out' => [$file, fn (RootCompose $c) => $c->attach('php', workDir: '/home/u/../v')];
        yield 'attach service that is an option' => [$file, fn (RootCompose $c) => $c->attach('--privileged')];
    }

    /** @param  callable(RootCompose): mixed  $build */
    #[DataProvider('refusedCompose')]
    public function test_a_compose_value_the_command_could_misread_is_refused_before_the_broker_is_asked(string $file, callable $build): void
    {
        $this->expectException(InvalidArgument::class);

        $build(Privileged::compose($file));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedEngineCompose(): iterable
    {
        yield 'service that is an option' => ['/opt/engine', '--build'];
        yield 'relative project directory' => ['opt/engine', 'registry-proxy'];
    }

    #[DataProvider('refusedEngineCompose')]
    public function test_an_engine_compose_value_the_command_could_misread_is_refused_before_the_broker_is_asked(string $directory, string $service): void
    {
        $this->expectException(InvalidArgument::class);

        Privileged::engineCompose($directory)->upWithoutDependencies($service);
    }
}
