<?php

namespace Tests\Unit\Deploy\Health;

use App\Lib\Deploy\Health\CliUsage;
use App\System\Project\Dind\AppHealth;
use PHPUnit\Framework\TestCase;

/**
 * A container that keeps exiting 0 after printing its own help is a command-line tool started without the command
 * that runs its server: kubeflow/hub (cobra, Dockerfile ENTRYPOINT with no CMD) and nhost/nhost (urfave/cli, the Go
 * recipe's `./app`).
 */
class CliUsageTest extends TestCase
{
    /** kubeflow/hub's model-registry, as `docker compose logs --timestamps` printed it on a deploy. */
    private const COBRA = <<<'TXT'
app-1  | 2026-12-10T14:41:38.207971426Z The model-registry is a rest server that stores metadata
app-1  | 2026-12-10T14:41:38.208050921Z for ML applications.
app-1  | 2026-12-10T14:41:38.208059727Z
app-1  | 2026-12-10T14:41:38.208087802Z Usage:
app-1  | 2026-12-10T14:41:38.208093093Z   model-registry [command]
app-1  | 2026-12-10T14:41:38.208098142Z
app-1  | 2026-12-10T14:41:38.208103322Z Available Commands:
app-1  | 2026-12-10T14:41:38.208108593Z   catalog     Catalog API server
app-1  | 2026-12-10T14:41:38.208113803Z   completion  Generate the autocompletion script for the specified shell
app-1  | 2026-12-10T14:41:38.208119213Z   help        Help about any command
app-1  | 2026-12-10T14:41:38.208124524Z   proxy       Starts the go OpenAPI proxy server to connect to a metadata store
app-1  | 2026-12-10T14:41:38.208129994Z
app-1  | 2026-12-10T14:41:38.208134974Z Flags:
app-1  | 2026-12-10T14:41:38.208140104Z       --alsologtostderr                   log to standard error as well as files
app-1  | 2026-12-10T14:41:38.208145545Z   -c, --config string                     config file (default is $HOME/.model-registry.yaml)
app-1  | 2026-12-10T14:41:38.208301418Z Use "model-registry [command] --help" for more information about a command.
TXT;

    /** nhost/nhost's CLI (urfave/cli), started by the Go recipe as `./app`. */
    private const URFAVE = <<<'TXT'
app-1  | 2026-12-09T16:14:20.681517485Z [panelalpha] start: serve
app-1  | 2026-12-09T16:14:20.719733132Z NAME:
app-1  | 2026-12-09T16:14:20.719776355Z    nhost - A new cli application
app-1  | 2026-12-09T16:14:20.719784952Z USAGE:
app-1  | 2026-12-09T16:14:20.719788690Z    nhost [global options] [command [command options]]
app-1  | 2026-12-09T16:14:20.719830170Z COMMANDS:
app-1  | 2026-12-09T16:14:20.719834046Z    config              Perform config operations
app-1  | 2026-12-09T16:14:20.719837855Z    deployments         Manage deployments
app-1  | 2026-12-09T16:14:20.719841512Z    dev                 Operate local development environment
app-1  | 2026-12-09T16:14:20.719845208Z    up                  Start local development environment
app-1  | 2026-12-09T16:14:20.719848906Z    down                Stop local development environment
app-1  | 2026-12-09T16:14:20.719900000Z    help, h             Shows a list of commands or help for one command
app-1  | 2026-12-09T16:14:20.719910000Z
app-1  | 2026-12-09T16:14:20.719920000Z GLOBAL OPTIONS:
app-1  | 2026-12-09T16:14:20.719930000Z    --root-folder string       Root folder of project
TXT;

    private const LOOP = AppHealth::RESTART_LOOP_TITLE.' Docker reports app (Restarting (0) 29 seconds ago). '
        .'Nothing answered on any published port because the process keeps exiting. '
        .'Read the container output; the reason it exits is there.';

    public function test_a_cobra_help_page_lists_its_commands_without_the_built_in_ones(): void
    {
        $commands = CliUsage::commands(self::COBRA);

        $this->assertSame(['catalog', 'proxy'], array_column($commands ?? [], 'name'));
        $this->assertSame(['catalog', 'proxy'], CliUsage::servers($commands ?? []));
    }

    public function test_an_urfave_help_page_with_no_server_command_says_the_repository_may_not_be_a_web_app(): void
    {
        $commands = CliUsage::commands(self::URFAVE);

        $this->assertSame(['config', 'deployments', 'dev', 'up', 'down'], array_column($commands ?? [], 'name'));
        $this->assertSame([], CliUsage::servers($commands ?? []));
        $this->assertStringContainsString('may not be a web application', CliUsage::sentence($commands ?? []));
    }

    public function test_the_sentence_names_the_server_commands(): void
    {
        $sentence = CliUsage::sentence(CliUsage::commands(self::COBRA) ?? []);

        $this->assertStringStartsWith(CliUsage::MARK, $sentence);
        $this->assertStringContainsString('`catalog` or `proxy`', $sentence);
    }

    public function test_a_command_named_serve_is_a_server_whatever_its_description(): void
    {
        $commands = CliUsage::commands("Usage:\n  netronome [command]\n\nAvailable Commands:\n  serve       Start the Netronome\n  migrate     Run migrations\n");

        $this->assertSame(['serve'], CliUsage::servers($commands ?? []));
    }

    /** A description that only mentions a server elsewhere does not start one. */
    public function test_a_command_that_uses_a_server_is_not_named_as_the_one_that_starts_it(): void
    {
        $commands = CliUsage::commands("Usage:\n  tool [command]\n\nAvailable Commands:\n"
            ."  login       Log in to the server\n  connect     Connect to the API server\n  fetch       Fetch a page over HTTP\n"
            ."  migrate     Run migrations on the server\n  listen      Listen for events\n  board       Start the web interface\n"
            ."  docs        Serve the documentation\n");

        $this->assertSame(['board', 'docs'], CliUsage::servers($commands ?? []));
    }

    /** A crash that prints its usage line, a stack trace or a log is not a help page. */
    public function test_output_without_a_usage_line_and_a_command_list_is_not_a_help_page(): void
    {
        $this->assertNull(CliUsage::commands("Error: required flag \"config\" not set\nUsage:\n  app --config FILE [flags]\n\nFlags:\n  -h, --help   help\n"));
        $this->assertNull(CliUsage::commands("Commands:\n  build   Build it\n"));
        $this->assertNull(CliUsage::commands("panic: runtime error\ngoroutine 1 [running]:\nmain.main()\n"));
        $this->assertNull(CliUsage::commands(''));
    }

    public function test_the_application_loop_that_exits_cleanly_gains_the_sentence(): void
    {
        $checks = [
            ['id' => 'no-welcome-page', 'severity' => 'warning', 'message' => 'Still the welcome page.'],
            ['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => self::LOOP],
        ];

        $explained = AppHealth::withCliUsage($checks, self::COBRA);

        $this->assertNotNull($explained);
        $this->assertSame($checks[0], $explained['checks'][0]);
        $this->assertSame(self::LOOP.' '.$explained['sentence'], $explained['checks'][1]['message']);
        $this->assertNull(AppHealth::withCliUsage($explained['checks'], self::COBRA), 'explained once');
    }

    public function test_other_loops_and_other_output_are_left_alone(): void
    {
        $crash = str_replace('Restarting (0)', 'Restarting (1)', self::LOOP);
        $backing = 'A backing service is restarting: db (restarting, last exit 0, restarted 3 times).';

        $this->assertNull(AppHealth::withCliUsage([['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => $crash]], self::COBRA));
        $this->assertNull(AppHealth::withCliUsage([['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => $backing]], self::COBRA));
        $this->assertNull(AppHealth::withCliUsage([['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => self::LOOP]], "listening\nexiting\n"));
        $this->assertNull(AppHealth::withCliUsage([], self::COBRA));
    }

    public function test_a_later_look_keeps_the_sentence_only_while_the_application_still_exits_cleanly(): void
    {
        $plain = [['id' => AppHealth::CHECK_RESTART_LOOPING, 'severity' => 'error', 'message' => self::LOOP]];
        $crash = [['message' => str_replace('Restarting (0)', 'Restarting (1)', self::LOOP)] + $plain[0]];
        $explained = AppHealth::withCliUsage($plain, self::COBRA)['checks'] ?? [];

        $this->assertSame($explained, AppHealth::keepingCliUsage($plain, $explained));
        $this->assertSame($crash, AppHealth::keepingCliUsage($crash, $explained));
        $this->assertSame([], AppHealth::keepingCliUsage([], $explained));
        $this->assertSame($plain, AppHealth::keepingCliUsage($plain, $plain));
    }
}
