<?php

namespace Tests\Unit\Deploy\Telemetry;

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\Telemetry\DeployReport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * A start that failed because another container in the account publishes the port: the launcher's sentence says so, and
 * the report has to carry it as an explained failure with a rule, not as an unexplained signature.
 */
class PortHeldInAccountReportTest extends TestCase
{
    private const USERNAME = 'acme7x';

    /** @return array<string, array{string, string}> */
    public static function sentences(): array
    {
        return [
            'holder named' => [
                'Port 8080 is already allocated inside the account by the container '.self::USERNAME.'-holder, so the new '
                    .'version could not start. Stop that container and deploy again.',
                'Port 8080 is already allocated inside the account by the container <account>-holder, so the new version',
            ],
            'holder of a compose project' => [
                'Port 8080 is already allocated inside the account by the container manual-web-1 (service \'web\' of the '
                    .'compose project \'manual\'), so the new version could not start. Stop that container and deploy again.',
                'Port 8080 is already allocated inside the account by the container manual-web-1 (service \'web\'',
            ],
            'holder not found' => [
                'Port 8080 is already allocated inside the account and no container of this project publishes it, so the '
                    .'new version could not start. Another container in the account holds it: stop it and deploy again.',
                'Port 8080 is already allocated inside the account and no container of this project publishes it',
            ],
        ];
    }

    #[DataProvider('sentences')]
    public function test_the_launchers_sentence_is_an_explained_failure(string $sentence, string $expected): void
    {
        $failure = $this->failureOf('Failed to start app: '.$sentence."\n".$this->daemonLines());

        $this->assertSame('port-held-in-account', $failure['rule']);
        $this->assertTrue($failure['explained']);
        $this->assertStringStartsWith($expected, (string) $failure['message']);
        $this->assertStringNotContainsString(self::USERNAME, (string) $failure['message']);
        $this->assertStringNotContainsString('Error response from daemon', (string) $failure['message']);
    }

    public function test_the_explainer_passes_the_sentence_as_it_is(): void
    {
        $sentence = self::sentences()['holder not found'][0];

        $this->assertSame(
            ['rule' => 'port-held-in-account', 'message' => $sentence],
            DeployFailureExplainer::match($sentence."\n".$this->daemonLines())
        );
    }

    /** Docker's own line, with no sentence in front of it, says nothing about the holder: it stays unexplained. */
    public function test_the_daemons_bind_error_alone_is_not_claimed(): void
    {
        $failure = $this->failureOf($this->daemonLines());

        $this->assertNull($failure['rule']);
        $this->assertFalse($failure['explained']);
    }

    private function daemonLines(): string
    {
        $bind = 'Error response from daemon: failed to set up container networking: driver failed programming external '
            .'connectivity on endpoint project-web-1 (63657d0c): Bind for '.TestNetwork::ANY.':8080 failed: port is already allocated';

        return "Container project-web-1 {$bind}\n{$bind}";
    }

    /**
     * @return array{stage: ?string, rule: ?string, explained: bool, message: ?string, signature: string}
     */
    private function failureOf(string $error): array
    {
        $report = DeployReport::build([
            'id' => '01JGXR0000000000000000000B',
            'occurred_at' => 1756137600,
            'outcome' => DeployReport::OUTCOME_FAILED,
            'tier' => DeployReport::TIER_METADATA,
            'install_id' => 'install-abc',
            'username' => self::USERNAME,
            'latest' => ['id' => '20260825-131200-a1b2c3', 'stage' => 'running'],
            'details' => ['deploy_strategy' => 'compose'],
            'error' => $error,
            'signal' => null,
        ]);

        return $report['failure'];
    }
}
