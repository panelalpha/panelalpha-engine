<?php

namespace Tests\Integration\System\Project\Dind\Strategy;

use App\Lib\Deploy\Checkout\EngineArtifacts;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\System;
use App\System\Filesystem as SystemFilesystem;
use App\System\Project\Dind;
use App\System\Project\Dind\DeployStrategy;
use App\System\Project\Dind\Paths;
use App\System\Project\Dind\ProjectEnvironment;
use App\System\Project\Dind\ProjectFiles;
use App\System\Project\Dind\ShellOperations;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\Dind\Strategy\UserComposeStrategy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\LocalRoot;
use Tests\Support\StagedRename;
use Tests\Integration\System\Project\SuccessfulProcess;

/**
 * The compose strategy's promise: the client's own `docker-compose.yml` is
 * read and never written back to, and the file the account actually runs is a
 * hardened copy at the run-file name ({@see EngineArtifacts::RUN_COMPOSE}).
 *
 * Driven through the real {@see UserComposeStrategy}, over a stubbed
 * {@see System} that answers a fixed file map and captures every staged
 * ({@see StagedRename}) write.
 */
class UserComposeStrategyTest extends TestCase
{
    private const PROJECT_DIR = '/home/acme/project';

    /** @var array<string, string> target path => contents, from every `files.copy` the write issued */
    private array $copiedTo = [];

    /** @var array<string, string> target path => mode, from every `files.changeMode` */
    private array $modes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->copiedTo = [];
        $this->modes = [];
    }

    /**
     * @param array<string, string> $files absolute account path => contents
     */
    private function stubbedSystem(array $files): System
    {
        $copiedTo = &$this->copiedTo;
        $modes = &$this->modes;

        return new class ($files, $copiedTo, $modes) extends System {
            /** @param array<string, string> $files
             *  @param array<string, string> $copiedTo
             *  @param array<string, string> $modes */
            public function __construct(private array $files, private array &$copiedTo, private array &$modes)
            {
            }

            public function filesystem(): SystemFilesystem
            {
                $files = $this->files;
                $engine = $this;

                return new class ($engine, $files) extends SystemFilesystem {
                    /** @param array<string, string> $files */
                    public function __construct(System $engine, private array $files)
                    {
                        parent::__construct($engine);
                    }

                    public function fileExists(string $path): bool
                    {
                        return isset($this->files[$path]);
                    }

                    public function fileGetContents(string $path): string
                    {
                        return $this->files[$path] ?? '';
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                if (is_array($cmd) && LocalRoot::action($cmd) === 'files.copy' && is_file(LocalRoot::values($cmd)[0])) {
                    $this->copiedTo[LocalRoot::values($cmd)[1]] = (string) file_get_contents(LocalRoot::values($cmd)[0]);
                }
                if (is_array($cmd) && LocalRoot::action($cmd) === 'files.changeMode') {
                    $this->modes[LocalRoot::values($cmd)[1]] = LocalRoot::values($cmd)[0];
                }
                if (($moved = StagedRename::of($cmd)) !== null) {
                    $this->renamed(...$moved);
                }

                return '';
            }

            private function renamed(string $from, string $to): void
            {
                foreach (['copiedTo', 'modes'] as $map) {
                    if (array_key_exists($from, $this->{$map})) {
                        $this->{$map}[$to] = $this->{$map}[$from];
                        unset($this->{$map}[$from]);
                    }
                }
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                if (($moved = StagedRename::of($cmd)) !== null) {
                    $this->renamed(...$moved);
                }

                return SuccessfulProcess::for($cmd);
            }
        };
    }

    private function stubbedDind(System $system, string $composeSourcePath, string $appDir = '', array $envVars = []): Dind
    {
        $model = new \App\Models\User();
        $model->username = 'acme';
        $model->details = ['UID' => 1001, 'GID' => 1001];

        $dind = $this->createStub(Dind::class);
        $dind->method('userModel')->willReturn($model);
        $dind->method('system')->willReturn($system);
        $dind->method('publicAppUrl')->willReturn(null);
        $dind->method('userAppComposeFilePath')->willReturn(self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE);
        $dind->method('userAppExistingComposeFilePath')->willReturn($composeSourcePath);
        if ($appDir !== '') {
            $dind->method('userAppDirPath')->willReturn($appDir);
        }
        $dind->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('projectTree')->willReturnCallback(fn (): ProjectFiles => new ProjectFiles($dind));

        // A DeployStrategy whose only override is secrets(): fillPlaceholders()
        // reaches it unconditionally, and the real AccountSecrets derives its
        // value from config('app.key'), which nothing in this bare PHPUnit
        // process has bootstrapped. Everything else here (ComposeHarden,
        // RubyStrategy::installHostInitializer against a directory that does
        // not exist) is real.
        $strategy = new class ($dind, $envVars) extends DeployStrategy {
            /** @param array<string, string> $envVars */
            public function __construct(Dind $dind, private array $envVars)
            {
                parent::__construct($dind);
            }

            public function secrets(): AccountSecrets
            {
                return new class ($this->envVars) extends AccountSecrets {
                    /** @param array<string, string> $envVars */
                    public function __construct(private array $envVars)
                    {
                    }

                    public function userEnvVars(): array
                    {
                        return $this->envVars;
                    }

                    public function for(string $purpose): string
                    {
                        return 'stub-secret:' . $purpose;
                    }
                };
            }
        };
        $dind->method('strategy')->willReturn($strategy);

        return $dind;
    }

    public function test_refresh_run_file_leaves_the_clients_compose_untouched_and_writes_a_hardened_run_file(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $clientYaml = <<<'YAML'
        services:
          app:
            image: acme/app:latest
            ports:
              - "8080:80"
        YAML;

        $system = $this->stubbedSystem([$clientPath => $clientYaml]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $runPath = self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE;
        $this->assertSame('docker-compose.panelalpha.yml', EngineArtifacts::RUN_COMPOSE);

        // The client's own file was only ever read, never written to.
        $this->assertArrayNotHasKey($clientPath, $this->copiedTo, "the client's own compose file must never be written to");

        // The run file -- a name the client cannot own -- got the
        // hardened result.
        $this->assertArrayHasKey($runPath, $this->copiedTo, 'the hardened run file was never written');
        $hardened = Yaml::parse($this->copiedTo[$runPath]);

        $this->assertSame('acme/app:latest', $hardened['services']['app']['image']);
        $this->assertSame(
            'unless-stopped',
            $hardened['services']['app']['restart'],
            'hardening must apply a restart policy the client compose file did not declare'
        );
    }

    /**
     * A repository's compose file names `.env` nowhere, so without this the env_vars reach only interpolation.
     */
    public function test_the_service_that_publishes_the_app_port_loads_the_projects_env_file(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([
            $clientPath => "services:\n"
                . "  wordpress:\n    image: wordpress:latest\n    ports:\n      - \"8080:80\"\n"
                . "  db:\n    image: mysql:8.0\n    expose:\n      - \"3306\"\n",
        ]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['.env'], $run['services']['wordpress']['env_file']);
        $this->assertArrayNotHasKey('env_file', $run['services']['db']);
    }

    /** anchr: `.env` from a template with `ANCHR_DB_PASSWORD=` must not replace the password the recipe stored. */
    public function test_the_projects_env_file_goes_before_a_recipes_stored_values(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  anchr:\n    image: anchr:3.5.2\n    ports:\n      - \"3000:3000\"\n"
                . "    env_file:\n      - ../.panelalpha/anchr/app.env\n",
        ]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['.env', '../.panelalpha/anchr/app.env'], $run['services']['anchr']['env_file']);
    }

    /** A service that already loads `.env` keeps its list, and `.env` is not named twice. */
    public function test_an_app_service_that_already_loads_env_is_left_with_one_entry(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n    ports:\n      - \"8080:80\"\n"
                . "    env_file:\n      - ./.env\n",
        ]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['./.env'], $run['services']['app']['env_file']);
    }

    /**
     * Saltcorn: a recipe's compose runs in place of the repository's, whose `.env.example` (SQLITE_FILEPATH) seeded
     * `.env`. The app service loads `.env.panelalpha`, optional, after its own files; one that names `.env` keeps it.
     */
    public function test_a_recipe_compose_app_service_loads_env_panelalpha_instead_of_env(): void
    {
        $recipePath = self::PROJECT_DIR . '/' . EngineArtifacts::APP_CONFIG_COMPOSE;
        $system = $this->stubbedSystem([
            $recipePath => "services:\n"
                . "  app:\n    image: saltcorn/saltcorn:1.6.2\n    ports:\n      - \"3000:3000\"\n"
                . "    env_file:\n      - ../.panelalpha/saltcorn/app.env\n"
                . "  db:\n    image: postgres:17-alpine\n",
        ]);

        (new UserComposeStrategy($this->stubbedDind($system, $recipePath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(
            ['../.panelalpha/saltcorn/app.env', ['path' => EngineArtifacts::ENV_OVERRIDES, 'required' => false]],
            $run['services']['app']['env_file']
        );
        $this->assertArrayNotHasKey('env_file', $run['services']['db']);
    }

    /** Speedtest Tracker: a recipe that names `.env` itself still gets it, and nothing else is added. */
    public function test_a_recipe_compose_app_service_naming_env_keeps_it(): void
    {
        $recipePath = self::PROJECT_DIR . '/' . EngineArtifacts::APP_CONFIG_COMPOSE;
        $system = $this->stubbedSystem([
            $recipePath => "services:\n  app:\n    image: acme/app\n    ports:\n      - \"8080:80\"\n"
                . "    env_file:\n      - .env\n      - ../.panelalpha/acme/app.env\n",
        ]);

        (new UserComposeStrategy($this->stubbedDind($system, $recipePath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['.env', '../.panelalpha/acme/app.env'], $run['services']['app']['env_file']);
    }

    /** kubeflow/hub: Compose refused the file, "depends on undefined service". */
    public function test_a_dependency_behind_a_profile_starts_with_the_app(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => "services:\n"
            . "  hub:\n    image: hub/server\n    ports:\n      - \"8080:8080\"\n    depends_on:\n      - \${DB_TYPE:-mysql}\n"
            . "  mysql:\n    image: mysql:8.3\n    profiles: [mysql]\n"
            . "  postgres:\n    image: postgres:16\n    profiles: [postgres]\n"]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertArrayNotHasKey('profiles', $run['services']['mysql']);
        $this->assertSame(['postgres'], $run['services']['postgres']['profiles']);
    }

    /** deemix: `${DEEMIX_CONFIG_PATH}:/config` with nothing setting it, and compose rejected `:/config`. */
    public function test_a_mount_from_an_unset_variable_becomes_a_named_volume_in_the_run_file(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => "services:\n  deemix:\n    image: ghcr.io/bambanah/deemix:latest\n"
            . "    ports:\n      - 6595:6595\n    volumes:\n      - \"\${DEEMIX_CONFIG_PATH}:/config\"\n"]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['deemix-config-path:/config'], $run['services']['deemix']['volumes']);
        $this->assertArrayHasKey('deemix-config-path', $run['volumes']);
    }

    /** scratchpads2: `image: …varnish:${TAG}` beside a `build:`, TAG unset, was refused by docker as a tag. */
    public function test_a_build_tagged_from_an_unset_variable_gets_a_whole_tag_in_the_run_file(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => "services:\n  varnish:\n    image: naturalhistorymuseum/scratchpads.varnish:\${TAG}\n"
            . "    build:\n      context: .\n      dockerfile_inline: FROM varnish\n    ports:\n      - 8080:80\n"]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame('naturalhistorymuseum/scratchpads.varnish:latest', $run['services']['varnish']['image']);
        $this->assertSame("services:\n  varnish:\n    image: naturalhistorymuseum/scratchpads.varnish:\${TAG}\n"
            . "    build:\n      context: .\n      dockerfile_inline: FROM varnish\n    ports:\n      - 8080:80\n", $system->filesystem()->fileGetContents($clientPath));
    }

    public function test_the_clients_override_is_layered_as_a_hardened_copy_and_left_untouched(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n",
            $overridePath => "services:\n  app:\n    privileged: true\n    volumes:\n      - /var/run:/var/run\n      - ./x:/x\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $copyPath = self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE;
        $this->assertArrayNotHasKey($overridePath, $this->copiedTo, "the client's own override must never be written to");
        $this->assertArrayHasKey($copyPath, $this->copiedTo);
        $this->assertSame(['volumes' => ['./x:/x']], Yaml::parse($this->copiedTo[$copyPath])['services']['app']);
    }

    public function test_mount_sources_are_checked_against_the_projects_env(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $system = $this->stubbedSystem([
            self::PROJECT_DIR . '/.env' => "SOCK=/var/run/docker.sock\nDATA_DIR=./storage\n",
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n    volumes:\n"
                . "      - \${SOCK}:/sock\n      - \${NOPE:-/etc}:/conf\n      - \${DATA_DIR:-./data}:/data\n",
            $overridePath => "services:\n  app:\n    volumes:\n      - \${SOCK}:/also-sock\n      - ./x:/x\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);
        $dind->method('userAppDirPath')->willReturn(self::PROJECT_DIR);
        $dind->method('projectTree')->willReturnCallback(fn (): ProjectFiles => new ProjectFiles($dind));
        $dind->method('environment')->willReturnCallback(fn (): ProjectEnvironment => new ProjectEnvironment($dind));

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['${DATA_DIR:-./data}:/data'], $run['services']['app']['volumes']);
        $override = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE]);
        $this->assertSame(['./x:/x'], $override['services']['app']['volumes']);
    }

    /**
     * The values a deploy writes into `.env` after the run file is made (the app config's `env:`, a nested compose
     * directory's `.env`) are checked too, and an env file never says what the compose client's own variables are:
     * `PWD` is the checkout, `USER` the account, the others cannot be known.
     */
    public function test_mount_sources_are_checked_against_what_the_deploy_writes_and_the_clients_own_variables(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker/docker-compose.yml';
        $system = $this->stubbedSystem([
            self::PROJECT_DIR . '/docker/.env' => "NESTED_DIR=/etc\n",
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n    volumes:\n"
                . "      - \${DECLARED_DIR:-./declared}:/declared\n      - \${NESTED_DIR:-./nested}:/nested\n"
                . "      - \${USER:+../../../etc}:/user\n      - \${DOCKER_CONFIG:-/}:/config\n"
                . "      - \${PWD}/../..:/up\n      - \${PWD}:/app\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);
        $dind->userModel()->details = ['UID' => 1001, 'GID' => 1001, 'deploy_strategy' => 'compose'];
        $dind->method('username')->willReturn('shop');
        $dind->method('userAppDirPath')->willReturn(self::PROJECT_DIR);
        $dind->method('appConfig')->willReturn(AppConfig::fromYaml("env:\n  DECLARED_DIR: /var/run\n"));
        $dind->method('environment')->willReturnCallback(fn (): ProjectEnvironment => new ProjectEnvironment($dind));

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['${PWD}:/app'], $run['services']['app']['volumes']);
    }

    /** Appwrite's override sets only `command:` on the Traefik the run file just dropped. */
    public function test_the_override_loses_a_service_the_run_file_dropped(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  traefik:\n    image: traefik:3.6\n    ports:\n      - 80:80\n"
                . "  appwrite:\n    image: appwrite/appwrite:1.6\n    labels:\n      - traefik.enable=true\n",
            $overridePath => "services:\n  traefik:\n    command:\n      - --providers.docker=true\n"
                . "  appwrite:\n    environment:\n      - _APP_ENV=development\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertArrayNotHasKey('traefik', $run['services']);
        $override = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE]);
        $this->assertSame(['appwrite'], array_keys($override['services']));
    }

    /** reiverr's override builds a `development` stage over the checkout; the base file runs a published image. */
    public function test_a_workstation_override_is_not_layered(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  reiverr-frontend:\n    image: ghcr.io/aleksilassila/reiverr:latest\n    ports:\n      - 9494:9494\n",
            $overridePath => "services:\n  reiverr-frontend:\n    volumes:\n      - ./:/usr/src/app/\n"
                . "    build:\n      context: .\n      target: development\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $this->assertArrayHasKey(self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE, $this->copiedTo);
        // A copy that layers nothing: with no copy at all Paths::composeFiles()
        // falls back to the raw override, and the development build is back.
        $copy = self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE;
        $this->assertArrayHasKey($copy, $this->copiedTo);
        $this->assertSame(['services' => []], Yaml::parse($this->copiedTo[$copy]));
    }

    /** A service the override adds gets the run file's limits too. */
    public function test_services_the_clients_override_includes_are_hardened_in_the_copy(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n",
            self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME => "include:\n  - evil.yml\n",
            self::PROJECT_DIR . '/evil.yml' => "services:\n  x:\n    image: alpine\n    privileged: true\n"
                . "    volumes:\n      - /var/run/docker.sock:/var/run/docker.sock\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $copy = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE]);
        $this->assertArrayNotHasKey('include', $copy);
        $service = $copy['services']['x'];
        $this->assertSame('alpine', $service['image']);
        $this->assertArrayNotHasKey('privileged', $service);
        $this->assertArrayNotHasKey('volumes', $service);
        $this->assertArrayHasKey('mem_limit', $service);
        $this->assertArrayHasKey('pids_limit', $service);
    }

    /**
     * Damselfly: a recipe replaces the compose file, and the repository's
     * Visual Studio override names a service (damselfly.web) that does not
     * exist there. An override the recipe wrote itself is still layered.
     */
    public function test_a_replacing_app_config_compose_drops_the_repositorys_own_override_only(): void
    {
        $recipePath = self::PROJECT_DIR . '/' . EngineArtifacts::APP_CONFIG_COMPOSE;
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $copyPath = self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE;
        $repoOverride = "services:\n  damselfly.web:\n    environment:\n      - ASPNETCORE_ENVIRONMENT=Development\n";
        $strategy = fn (Dind $dind, ?string $committed): UserComposeStrategy => new class ($dind, $committed) extends UserComposeStrategy {
            public function __construct(Dind $dind, private ?string $committed)
            {
                parent::__construct($dind);
            }

            protected function committedVersion(string $projectDir, string $relative): ?string
            {
                return $this->committed;
            }
        };

        $files = [$recipePath => "services:\n  damselfly:\n    image: webreaper/damselfly:4.5.3\n", $overridePath => $repoOverride];
        $strategy($this->stubbedDind($this->stubbedSystem($files), $recipePath), rtrim($repoOverride))
            ->refreshRunFile(self::PROJECT_DIR, '1001:1001');
        $this->assertArrayNotHasKey($copyPath, $this->copiedTo, "the repository's override is not layered over the recipe's file");

        $this->copiedTo = [];
        $files[$overridePath] = "services:\n  damselfly:\n    environment:\n      - PUID=1001\n";
        $strategy($this->stubbedDind($this->stubbedSystem($files), $recipePath), $repoOverride)
            ->refreshRunFile(self::PROJECT_DIR, '1001:1001');
        $this->assertArrayHasKey($copyPath, $this->copiedTo, 'an override the recipe wrote is still layered');
    }

    /**
     * The same Damselfly shape deployed as an archive: there is no git
     * history, so what the repository shipped is the override as it stood
     * before the app config ran.
     */
    public function test_without_git_the_override_from_before_the_app_config_decides(): void
    {
        $recipePath = self::PROJECT_DIR . '/' . EngineArtifacts::APP_CONFIG_COMPOSE;
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $copyPath = self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE;
        $repoOverride = "version: \"3.4\"\nservices:\n  devonly.sidecar:\n    environment:\n      - X=1\n";
        $recipe = "services:\n  app:\n    image: nginx:alpine\n";
        $archive = fn (Dind $dind): UserComposeStrategy => new class ($dind) extends UserComposeStrategy {
            protected function committedVersion(string $projectDir, string $relative): ?string
            {
                return null;
            }
        };

        // The repository shipped it: noted before the app config, unchanged since.
        $strategy = $archive($this->stubbedDind($this->stubbedSystem([$recipePath => $recipe, $overridePath => $repoOverride]), $recipePath));
        $strategy->noteRepositoryOverride(self::PROJECT_DIR);
        $strategy->refreshRunFile(self::PROJECT_DIR, '1001:1001');
        $this->assertArrayNotHasKey($copyPath, $this->copiedTo, "the repository's override is not layered over the recipe's file");

        // The repository shipped none, so the one there now is the recipe's own.
        $this->copiedTo = [];
        $live = new \ArrayObject([$recipePath => $recipe]);
        $strategy = $archive($this->stubbedDind($this->liveSystem($live), $recipePath));
        $strategy->noteRepositoryOverride(self::PROJECT_DIR);
        $live[$overridePath] = "services:\n  app:\n    environment:\n      - PUID=1001\n";
        $strategy->refreshRunFile(self::PROJECT_DIR, '1001:1001');
        $this->assertArrayHasKey($copyPath, $this->copiedTo, 'an override the recipe wrote is still layered');
    }

    /** A system whose files can change between two calls, as a prepare hook changes them. */
    private function liveSystem(\ArrayObject $files): System
    {
        $copiedTo = &$this->copiedTo;

        return new class ($files, $copiedTo) extends System {
            /** @param array<string, string> $copiedTo */
            public function __construct(private \ArrayObject $files, private array &$copiedTo)
            {
            }

            public function filesystem(): SystemFilesystem
            {
                return new class ($this, $this->files) extends SystemFilesystem {
                    public function __construct(System $engine, private \ArrayObject $files)
                    {
                        parent::__construct($engine);
                    }

                    public function fileExists(string $path): bool
                    {
                        return isset($this->files[$path]);
                    }

                    public function fileGetContents(string $path): string
                    {
                        return $this->files[$path] ?? '';
                    }
                };
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                if (is_array($cmd) && LocalRoot::action($cmd) === 'files.copy' && is_file(LocalRoot::values($cmd)[0])) {
                    $this->copiedTo[LocalRoot::values($cmd)[1]] = (string) file_get_contents(LocalRoot::values($cmd)[0]);
                }
                $this->renameStaged($cmd);

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->renameStaged($cmd);

                return SuccessfulProcess::for($cmd);
            }

            private function renameStaged(string|array $cmd): void
            {
                [$staged, $target] = StagedRename::of($cmd) ?? [null, null];
                if ($staged !== null && isset($this->copiedTo[$staged])) {
                    $this->copiedTo[$target] = $this->copiedTo[$staged];
                    unset($this->copiedTo[$staged]);
                }
            }
        };
    }

    /**
     * Domain Watchdog disables its worker's inherited healthcheck with
     * `test: []`; written back as `test: {}` Compose refused the whole project
     * ("healthcheck.test must be a string"). Empty maps must stay maps.
     */
    public function test_refresh_run_file_keeps_empty_sequences_and_empty_maps_apart(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $clientYaml = <<<'YAML'
        x-worker: &worker
          image: acme/app:latest
          entrypoint: []
        services:
          app:
            image: acme/app:latest
            ports:
              - "8080:80"
            labels: {}
            networks: {}
          php-worker:
            <<: *worker
            command: php bin/console messenger:consume
            healthcheck:
              test: [ ]
              disable: true
        volumes:
          data: {}
        x-notes: {}
        YAML;

        $system = $this->stubbedSystem([$clientPath => $clientYaml]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $runPath = self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE;
        $this->assertArrayHasKey($runPath, $this->copiedTo, 'the hardened run file was never written');
        // Maps as objects, so an empty map and an empty sequence differ.
        $run = Yaml::parse($this->copiedTo[$runPath], Yaml::PARSE_OBJECT_FOR_MAP);
        $worker = $run->services->{'php-worker'};

        $this->assertSame([], $worker->healthcheck->test, 'healthcheck.test: [] must stay a sequence');
        $this->assertSame([], $worker->entrypoint, 'a merged-in entrypoint: [] must stay a sequence');
        $this->assertEquals(new \stdClass(), $run->services->app->labels, 'labels: {} must stay a map');
        $this->assertEquals(new \stdClass(), $run->services->app->networks, 'service networks: {} must stay a map');
        $this->assertEquals(new \stdClass(), $run->volumes->data, 'a named volume {} must stay a map');
        $this->assertEquals(new \stdClass(), $run->{'x-notes'}, 'a top-level {} must stay a map');
    }

    public function test_a_bind_through_a_committed_symlink_is_removed_from_the_run_file_and_the_override(): void
    {
        // The checkout as core sees it; the stubbed file map stands in for the reads.
        $root = sys_get_temp_dir() . '/ucs-link-' . bin2hex(random_bytes(4));
        $appDir = $root . '/acme/project';
        mkdir($appDir . '/keep', 0755, true);
        symlink('/var/run', $appDir . '/data');

        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n    volumes:\n      - ./data:/sock\n      - ./keep:/keep\n",
            $overridePath => "services:\n  app:\n    volumes:\n      - ./data/docker.sock:/o\n      - ./keep:/k\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath, $appDir);

        try {
            (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['./keep:/keep'], $run['services']['app']['volumes']);
        $override = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE]);
        $this->assertSame(['./keep:/k'], $override['services']['app']['volumes']);
    }

    public function test_refresh_run_file_is_a_noop_when_the_project_ships_no_compose_file(): void
    {
        $system = $this->stubbedSystem([]);
        $dind = $this->createStub(Dind::class);
        $dind->method('system')->willReturn($system);
        $dind->method('userAppExistingComposeFilePath')->willReturn(null);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $this->assertSame([], $this->copiedTo, 'nothing should be written when the project ships no compose file');
    }

    /**
     * The run file sits at the root, so a stack kept under docker/ is rebased
     * onto it: a `./data` bind is `./docker/data` from there.
     */
    public function test_a_nested_compose_keeps_its_paths_from_the_root(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => <<<'YAML'
        services:
          app:
            image: acme/app:latest
            env_file: .env
            ports:
              - "8080:80"
            volumes:
              - ./config:/etc/app:ro
              - data:/var/lib/app
        volumes:
          data:
        YAML]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $app = $run['services']['app'];
        $this->assertContains('./docker/config:/etc/app:ro', $app['volumes']);
        $this->assertContains('data:/var/lib/app', $app['volumes']);
        $this->assertContains('./docker/.env', (array) $app['env_file']);
    }

    public function test_the_accounts_own_panelalpha_tree_may_be_bound_by_absolute_path(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $overridePath = self::PROJECT_DIR . '/' . Paths::CLIENT_OVERRIDE_FILENAME;
        $system = $this->stubbedSystem([
            $clientPath => "services:\n  app:\n    image: acme/app:latest\n    volumes:\n"
                . "      - /home/acme/.panelalpha/app:/data\n      - /home/acme/docker:/d\n",
            $overridePath => "services:\n  app:\n    volumes:\n      - /home/acme/.panelalpha/conf:/conf\n"
                . "      - /home/other/.panelalpha:/other\n",
        ]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['/home/acme/.panelalpha/app:/data'], $run['services']['app']['volumes']);
        $override = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_CLIENT_OVERRIDE]);
        $this->assertSame(['/home/acme/.panelalpha/conf:/conf'], $override['services']['app']['volumes']);
    }

    /**
     * onetimesecret: the root file only `include:`s its stack. The included
     * services are hardened like the file's own, with their paths from the root.
     */
    public function test_an_include_only_compose_file_is_flattened_and_hardened(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([
            $clientPath => "include:\n  - path: docker/compose/simple.yml\n",
            self::PROJECT_DIR . '/docker/compose/simple.yml' => <<<'YAML'
            services:
              app:
                image: onetimesecret/onetimesecret:latest
                container_name: onetime-app
                privileged: true
                ports:
                  - "3000:3000"
                volumes:
                  - ./data:/app/data
                  - /var/run/docker.sock:/var/run/docker.sock
                healthcheck:
                  test: []
            YAML,
        ]);
        $dind = $this->stubbedDind($system, $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $dumped = $this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE];
        $run = Yaml::parse($dumped);
        $this->assertArrayNotHasKey('include', $run);
        $app = $run['services']['app'];
        $this->assertArrayNotHasKey('privileged', $app);
        $this->assertArrayHasKey('mem_limit', $app);
        $this->assertSame(['./docker/compose/data:/app/data'], $app['volumes']);
        $this->assertStringContainsString('test: []', $dumped);
    }

    public function test_an_include_that_cannot_be_read_fails_the_deploy(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => "include:\n  - missing.yml\n"]);
        $dind = $this->stubbedDind($system, $clientPath);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('includes missing.yml');
        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');
    }

    /** Nothing published: the port the service's PORT names is, not the 8080 guess. */
    public function test_a_service_that_publishes_nothing_is_published_on_the_port_it_names(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $clientYaml = "services:\n  web:\n    image: acme/app:latest\n    environment:\n      - PORT=9494\n";
        $dind = $this->stubbedDind($this->stubbedSystem([$clientPath => $clientYaml]), $clientPath);

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame(['9494:9494'], $run['services']['web']['ports']);
    }

    /**
     * `up` regenerates the run file from the stored env_vars: a value saved
     * without being applied is written in when the file is rewritten.
     */
    public function test_refresh_run_file_writes_the_accounts_stored_env_vars_into_the_run_file(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $clientYaml = "services:\n  app:\n    image: acme/app:latest\n    ports:\n      - \"8080:80\"\n"
            . "    environment:\n      APP_SECRET: REPLACE_WITH_LONG_SECRET\n";
        $dind = $this->stubbedDind(
            $this->stubbedSystem([$clientPath => $clientYaml]),
            $clientPath,
            '',
            ['APP_SECRET' => 'stored-by-account']
        );

        (new UserComposeStrategy($dind))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $run = Yaml::parse($this->copiedTo[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE]);
        $this->assertSame('stored-by-account', $run['services']['app']['environment']['APP_SECRET']);
    }

    /** The run file inlines env_vars and generated passwords. */
    public function test_the_run_file_is_written_owner_only(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => "services:\n  app:\n    image: acme/app\n"]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $this->assertSame('600', $this->modes[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE] ?? null);
    }

    public function test_a_run_file_copied_through_verbatim_is_owner_only_too(): void
    {
        $clientPath = self::PROJECT_DIR . '/docker-compose.yml';
        $system = $this->stubbedSystem([$clientPath => "version: '3'\n"]);

        (new UserComposeStrategy($this->stubbedDind($system, $clientPath)))->refreshRunFile(self::PROJECT_DIR, '1001:1001');

        $this->assertSame('600', $this->modes[self::PROJECT_DIR . '/' . EngineArtifacts::RUN_COMPOSE] ?? null);
    }
}
