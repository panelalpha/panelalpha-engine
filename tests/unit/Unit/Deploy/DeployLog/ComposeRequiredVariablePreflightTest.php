<?php

namespace Tests\Unit\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\System\Project\Dind\AppLauncher;
use PHPUnit\Framework\TestCase;

/**
 * Compose refusing a `${NAME:?}` nothing sets is the one failure a deploy cannot recover from later: no image it pulls
 * changes it. `AppLauncher` therefore asks before the first pull ({@see AppLauncher}), and has to
 * tell that refusal apart from every other reason Compose may refuse the file — those must keep reaching `up`, which
 * reports them as it always has.
 *
 * qaml-ai/camelAI, 22 Nov 2026: two identity-provider values nothing could set, refused only after 450 s of base-image
 * pulls and a build-slot wait.
 */
class ComposeRequiredVariablePreflightTest extends TestCase
{
    /** The refusal as `docker compose up` and `docker compose config --quiet` both print it. */
    private const REFUSAL = <<<'TXT'
error while interpolating services.app.environment.IDP_CLIENT_ID: required variable POMERIUM_IDP_CLIENT_ID is missing a value: Set POMERIUM_IDP_CLIENT_ID
error while interpolating services.pomerium.environment.AUTHENTICATE_SERVICE_URL: required variable POMERIUM_AUTHENTICATE_URL is missing a value: Set POMERIUM_AUTHENTICATE_URL
error while interpolating services.pomerium.environment.IDP_CLIENT_ID: required variable POMERIUM_IDP_CLIENT_ID is missing a value: Set POMERIUM_IDP_CLIENT_ID
TXT;

    public function test_it_recognises_the_refusal_the_pre_flight_may_stop_for(): void
    {
        $this->assertTrue(DeployFailureExplainer::missesRequiredComposeVariable(self::REFUSAL));
    }

    /** One code for the failure, whichever of the two commands found it. */
    public function test_the_pre_flight_and_up_name_the_same_rule(): void
    {
        $match = DeployFailureExplainer::match(self::REFUSAL);

        $this->assertNotNull($match);
        $this->assertSame('compose-required-variable', $match['rule']);
        $this->assertStringContainsString('POMERIUM_IDP_CLIENT_ID', $match['message']);
    }

    /** Every other reason Compose dislikes the file is `up`'s to report, not a reason to stop before it. */
    public function test_it_leaves_other_compose_refusals_to_up(): void
    {
        $this->assertFalse(DeployFailureExplainer::missesRequiredComposeVariable(
            'error while interpolating services.app.environment.APP_URL: invalid interpolation format for "environment" option in service "app"'
        ));
        $this->assertFalse(DeployFailureExplainer::missesRequiredComposeVariable('couldn\'t find env file: /home/project/.env.panelalpha'));
        $this->assertFalse(DeployFailureExplainer::missesRequiredComposeVariable(''));
    }
}
