<?php

namespace Tests\Unit\Deploy\Platform;

use App\System\Project\Dind\DeployStrategy;
use PHPUnit\Framework\TestCase;

/**
 * The prepare stage is reachable from every strategy: the dispatcher itself runs it, not one of its branches, so
 * `stage: prepare` runs on Laravel, Ruby, Go and Next projects too. A source-level check, since the alternative is a
 * full DinD account; the body is found by reflection, so moving the dispatcher fails on a missing method.
 */
class PrepareStageReachabilityTest extends TestCase
{
    private function applyMethodBody(): string
    {
        $reflected = new \ReflectionMethod(DeployStrategy::class, 'apply');
        $file = (string) $reflected->getFileName();
        $this->assertFileIsReadable($file);

        $lines = (array) file($file);
        $start = $reflected->getStartLine() - 1;

        return implode('', array_slice($lines, $start, $reflected->getEndLine() - $start));
    }

    public function test_apply_runs_the_prepare_stage_itself(): void
    {
        $this->assertStringContainsString(
            'prepare()->run(',
            $this->applyMethodBody(),
            'apply() must run the prepare stage, or app configs that declare '
            . 'prepare commands only get them on the compose path'
        );
    }

    /**
     * The compose path runs the platform's prepare at its own point — only
     * when there is no .env yet — so apply() must not run it twice for that
     * branch.
     */
    public function test_the_compose_branch_returns_before_the_shared_call(): void
    {
        $body = $this->applyMethodBody();

        $composeAt = strpos($body, 'userCompose()->apply(');
        $prepareAt = strpos($body, 'prepare()->run(');

        $this->assertIsInt($composeAt, 'the compose branch was not found in apply()');
        $this->assertIsInt($prepareAt, 'the shared prepare call was not found in apply()');
        $this->assertLessThan(
            $prepareAt,
            $composeAt,
            'the compose branch must return before apply() runs prepare itself'
        );
        $this->assertStringContainsString(
            'return;',
            substr($body, $composeAt, $prepareAt - $composeAt),
            'the compose branch must return rather than fall through'
        );
    }

    /**
     * The compose branch does still run it, just at its own point and under
     * its own condition — that is the whole reason it returns early above.
     */
    public function test_the_compose_branch_runs_the_prepare_stage_at_its_own_point(): void
    {
        $reflected = new \ReflectionMethod(
            \App\System\Project\Dind\Strategy\UserComposeStrategy::class,
            'apply'
        );
        $lines = (array) file((string) $reflected->getFileName());
        $start = $reflected->getStartLine() - 1;
        $body = implode('', array_slice($lines, $start, $reflected->getEndLine() - $start));

        $this->assertStringContainsString('->run(', $body);
        $this->assertStringContainsString('.env', $body, 'gated on the project having no .env yet');
    }
}
