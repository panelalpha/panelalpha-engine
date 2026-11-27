<?php

namespace Tests\Unit\System\Privileged;

use App\System\Privileged;
use App\System\Privileged\ComposeStack;
use App\System\Privileged\RootAccountCompose;

/**
 * The request each caller of an `account-compose` action sends, for the cases in account-compose-cases.json, which the
 * broker's own tests plan to the docker client they pin.
 */
final class AccountComposeBrokerCases
{
    public const FILE = '/dockerfiles/root-broker/tests/account-compose-cases.json';

    private const HOME = '/home/alice';

    private const APP = self::HOME.'/project';

    private const DOCKER_CONFIG = self::HOME.'/.panelalpha-docker';

    private const LOGINS = self::HOME.'/.panelalpha-registry-0123456789abcdef';

    private const NEXT_GENERATION = self::HOME.'/.panelalpha-next-generation.yml';

    private const INCOMING = self::HOME.'/.incoming/project';

    private const PLAN = self::HOME.'/.panelalpha/railpack-plan-tmp.json';

    private const FRONTEND = 'ghcr.io/railwayapp/railpack-frontend:latest';

    private const IMAGE = 'panelalpha-alice-app:latest';

    private const CACHE = 'type=registry,ref=panelalpha-cache-registry:5000/panelalpha-cache/github.com-acme-shop:main-railpack';

    /** @return list<array{name: string, broker: list<string>}> */
    public static function all(): array
    {
        $cases = [];
        foreach (self::calls() as $name => $request) {
            $cases[] = ['name' => $name, 'broker' => $request];
        }

        return $cases;
    }

    /** @return iterable<string, list<string>> */
    private static function calls(): iterable
    {
        foreach (self::stacks() as $stackName => $stack) {
            yield from self::asTheAccount($stackName, Privileged::accountCompose('alice', $stack));
            foreach (['no logins' => self::DOCKER_CONFIG, 'logins' => self::LOGINS] as $loginName => $config) {
                yield from self::deploy("{$stackName} {$loginName}", Privileged::accountCompose('alice', $stack)->asRoot($config));
            }
        }
        yield 'CopyVolumes::prepareVolumes' => Privileged::accountCompose('alice', new ComposeStack(self::INCOMING, [], [self::INCOMING.'/docker-compose.panelalpha.yml']))->create();
        yield 'RailpackStrategy::buildInScratch' => Privileged::accountCompose('alice')->buildPlan(self::APP, self::FRONTEND, [], self::PLAN, self::IMAGE);
        yield 'RailpackStrategy::buildInScratch logins cache' => Privileged::accountCompose('alice')->withDockerConfig(self::LOGINS)
            ->buildPlan(self::APP, self::FRONTEND, [self::CACHE], self::PLAN, self::IMAGE);
    }

    /** @return array<string, ComposeStack> */
    private static function stacks(): array
    {
        return [
            'minimal' => new ComposeStack(self::APP, [], [self::APP.'/docker-compose.panelalpha.yml']),
            'full' => new ComposeStack(
                self::APP,
                [self::APP.'/.env.panelalpha-compose', self::APP.'/.env.panelalpha'],
                [self::APP.'/docker-compose.panelalpha.yml', self::APP.'/docker-compose.panelalpha-client.override.yml', self::APP.'/docker-compose.panelalpha.override.yml'],
            ),
        ];
    }

    /** @return iterable<string, list<string>> */
    private static function asTheAccount(string $stack, RootAccountCompose $u): iterable
    {
        $r = $u->asRoot(self::DOCKER_CONFIG);

        yield "{$stack} ContainerOperations::composeStop" => $u->stop();
        yield "{$stack} ContainerOperations::composeStart" => $u->start();
        yield "{$stack} ContainerOperations::pullAndUp pull" => $u->pull();
        yield "{$stack} ContainerOperations::pullAndUp up" => $u->up(removeOrphans: true);
        yield "{$stack} ContainerOperations::runProjectAction up" => $u->up(removeOrphans: true);
        yield "{$stack} ContainerOperations::runProjectAction start" => $u->start();
        yield "{$stack} ContainerOperations::runProjectAction stop" => $u->stop();
        yield "{$stack} ContainerOperations::runProjectAction restart" => $u->restart();
        yield "{$stack} ContainerOperations::runProjectAction down" => $u->down();
        yield "{$stack} ContainerOperations::serviceAction start" => $u->start('web');
        yield "{$stack} ContainerOperations::serviceAction stop" => $u->stop('web');
        yield "{$stack} ContainerOperations::serviceAction restart" => $u->restart('web');
        yield "{$stack} ContainerOperations::getServiceLogs" => $u->logs('web', 200);
        yield "{$stack} ContainerOperations::getServiceLogs since until" => $u->logs('web', 50, false, '2026-11-01T00:00:00Z', '2026-11-02 10:00');
        yield "{$stack} ContainerOperations::assertServiceExists" => $u->logs('web', 0);
        yield "{$stack} ContainerOperations::followServiceLogs" => $u->logs('web', 100, true);
        yield "{$stack} ContainerOperations::followServiceLogs since" => $u->logs('web', 100, true, '10m');
        yield "{$stack} ContainerOperations::listedServices" => $u->services();
        yield "{$stack} AccountTeardown::stopRestartedApp" => $u->stop();
        yield "{$stack} AccountTeardown::abortRunningDeploy" => $u->down(removeOrphans: true);
        yield "{$stack} AccountTeardown::abortRunningDeploy volumes" => $u->down(true, removeOrphans: true);
        yield "{$stack} AppLauncher::refuseUnreadableComposeFile" => $u->validate();
        yield "{$stack} AppLauncher::containerLogTail" => $u->logTail(60);
        yield "{$stack} AppPortAlignment::alignIfNeeded" => $r->up(build: false);
        yield "{$stack} PreviousVersion::composeUp" => $u->up(removeOrphans: true, build: false);
        yield "{$stack} PreviousVersion::composeUp recreate" => $u->up(removeOrphans: true, forceRecreate: true, build: false);
        yield "{$stack} PortBlockers::projectName" => $u->config();
        yield "{$stack} VolumeArchive::namedVolumes" => $u->config();
        yield "{$stack} ZeroDowntimeRedeploy::composeConfig" => $u->config();
        yield "{$stack} ZeroDowntimeRedeploy::startCopy" => $r->upBeside(self::NEXT_GENERATION, 'project-next', 'web');
        yield "{$stack} ZeroDowntimeRedeploy::startCopy recreate" => $r->upBeside(self::NEXT_GENERATION, 'project-next', 'web', true);
    }

    /** @return iterable<string, list<string>> */
    private static function deploy(string $prefix, RootAccountCompose $l): iterable
    {
        yield "{$prefix} AppLauncher::upInPlace build" => $l->up(removeOrphans: true, build: true);
        yield "{$prefix} AppLauncher::upInPlace no-build" => $l->up(removeOrphans: true, build: false);
        yield "{$prefix} AppLauncher::upInPlace recreate build" => $l->up(removeOrphans: true, forceRecreate: true, build: true);
        yield "{$prefix} AppLauncher::upInPlace recreate no-build" => $l->up(removeOrphans: true, forceRecreate: true, build: false);
        yield "{$prefix} AppLauncher::buildForRelease" => $l->build('release', 'web');
        yield "{$prefix} AppLauncher::runReleaseProcess" => $l->runService('release');
        yield "{$prefix} AppLauncher::pullImages" => $l->pull(['web', 'worker'], missingOnly: true);
        yield "{$prefix} AppLauncher::pullPublishedBuilds" => $l->pull(['web']);
        yield "{$prefix} AppLauncher::beginSwap" => $l->build();
        yield "{$prefix} AppLauncher::replaceBehind up" => $l->up(removeOrphans: true, build: false);
        yield "{$prefix} AppLauncher::replaceBehind recreate" => $l->recreate('web', 'worker');
    }
}
