<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;
use PHPUnit\Framework\TestCase;

/**
 * A compose file's `${NAME:?hint}` that nothing set: one rule for every repository, so the deploy says which variable to
 * set and telemetry groups them under one slug instead of one unexplained group per variable name.
 */
class DeployFailureExplainerRequiredVariableTest extends TestCase
{
    /** github.com/openclaw/openclaw-enterprise: a local development stack its own `occ dev up` fills. */
    public function test_names_the_variable_once_and_points_at_the_projects_own_tool(): void
    {
        $output = <<<'OUT'
error while interpolating services.bootstrap.environment.OCC_AGENT_NATIVE_ADMIN_DOMAIN: required variable OCC_DEVELOPMENT_AGENT_NATIVE_ADMIN_DOMAIN is missing a value: Agent DNS domain is required; use occ dev up
error while interpolating services.controller.environment.OCC_AGENT_NATIVE_ADMIN_DOMAIN: required variable OCC_DEVELOPMENT_AGENT_NATIVE_ADMIN_DOMAIN is missing a value: Agent DNS domain is required; use occ dev up
OUT;

        $match = DeployFailureExplainer::match($output);

        $this->assertSame('compose-required-variable', $match['rule'] ?? null);
        $this->assertSame(
            "The project's compose file requires the variable `OCC_DEVELOPMENT_AGENT_NATIVE_ADMIN_DOMAIN` and nothing sets it, "
            .'so Docker Compose stopped before any container was created. The file says: "Agent DNS domain is required; use occ dev up." '
            ."The engine fills required passwords, keys and the app's own address itself; this is a value only the project's owner "
            ."can choose. Set it under the project's environment variables and deploy again. The hint points at the project's own "
            .'setup command: such a compose file is usually meant to be started by that tool (often a local development stack), '
            .'and may need more than these variables to run on a server.',
            $match['message'],
        );
    }

    /** github.com/pomerium/pomerium's quickstart: an identity provider only its owner has. */
    public function test_names_every_missing_variable(): void
    {
        $output = <<<'OUT'
error while interpolating services.pomerium.environment.IDP_CLIENT_ID: required variable IDP_CLIENT_ID is missing a value
error while interpolating services.pomerium.environment.AUTHENTICATE_SERVICE_URL: required variable AUTHENTICATE_SERVICE_URL is missing a value: set the authenticate URL
error while interpolating services.verify.environment.IDP_CLIENT_ID: required variable IDP_CLIENT_ID is missing a value: client id from your IdP
OUT;

        $message = DeployFailureExplainer::match($output)['message'] ?? '';

        $this->assertStringContainsString('requires the variables `IDP_CLIENT_ID` and `AUTHENTICATE_SERVICE_URL` and nothing sets them', $message);
        $this->assertStringContainsString('The file says: "client id from your IdP; set the authenticate URL."', $message);
        $this->assertStringContainsString("Set them under the project's environment variables", $message);
        $this->assertStringNotContainsString('setup command', $message);
    }

    public function test_counts_the_variables_past_the_fifth(): void
    {
        $output = implode("\n", array_map(
            static fn (int $i): string => "required variable VAR_{$i} is missing a value",
            range(1, 7),
        ));

        $message = DeployFailureExplainer::match($output)['message'] ?? '';

        $this->assertStringContainsString('`VAR_4`, `VAR_5` and 2 more and nothing sets them', $message);
        $this->assertStringNotContainsString('VAR_6', $message);
        $this->assertStringNotContainsString('The file says', $message);
    }

    /** A hint that merely says how to choose a value is not a setup tool. */
    public function test_an_ordinary_hint_is_not_read_as_a_setup_command(): void
    {
        $message = DeployFailureExplainer::match(
            'required variable TEMPS_ADMIN_EMAIL is missing a value: use a real address for the first admin',
        )['message'] ?? '';

        $this->assertStringContainsString('`TEMPS_ADMIN_EMAIL`', $message);
        $this->assertStringNotContainsString('setup command', $message);
    }

    /** What telemetry and the customer's message read is the failing region of a compose deploy's output, not its progress. */
    public function test_the_failing_region_of_a_compose_deploy_is_explained(): void
    {
        $error = "Cloning into '/home/acct/project'...\n"
            ."Network openclaw_default Creating\n"
            .'error while interpolating services.controller.environment.OCC_AUTH_BASE_URL: required variable OCC_DEVELOPMENT_BROWSER_ORIGIN is missing a value: HTTPS browser origin is required';

        $region = FailureOutput::select($error);
        $match = DeployFailureExplainer::match($region !== '' ? $region : $error);

        $this->assertSame('compose-required-variable', $match['rule'] ?? null);
        $this->assertStringContainsString('`OCC_DEVELOPMENT_BROWSER_ORIGIN`', $match['message']);
    }
}
