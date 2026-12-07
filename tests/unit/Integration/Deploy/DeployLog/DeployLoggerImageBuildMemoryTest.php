<?php

namespace Tests\Integration\Deploy\DeployLog;

use App\Lib\Deploy\DeployLog\DeployLogger;
use Tests\TestCase;

/**
 * The image build's guard records its figure through a logger of its own ({@see DeployLogger::current()}); the deploy's
 * logger reads it back for the failure sentence and the report, and the figure goes with the deploy.
 */
class DeployLoggerImageBuildMemoryTest extends TestCase
{
    /** @var list<string> */
    private array $usernames = [];

    protected function tearDown(): void
    {
        gc_collect_cycles();
        foreach ($this->usernames as $username) {
            DeployLogger::deleteUserLogs($username);
        }
        parent::tearDown();
    }

    private function username(): string
    {
        $username = 'bmem-'.bin2hex(random_bytes(6));
        $this->usernames[] = $username;

        return $username;
    }

    public function test_another_logger_on_the_same_deploy_reads_the_figure(): void
    {
        $username = $this->username();
        $logger = DeployLogger::start($username);
        $this->assertNull($logger->imageBuildMemory());

        DeployLogger::current($username)?->recordImageBuildMemory(8192);

        $this->assertSame(8192, $logger->imageBuildMemory());
        $logger->finish(DeployLogger::STATUS_FAILED, 'The build ran out of memory.');
    }

    public function test_the_last_build_wins_and_nothing_is_not_a_figure(): void
    {
        $logger = DeployLogger::start($this->username());

        $logger->recordImageBuildMemory(4096);
        $logger->recordImageBuildMemory(0);
        $this->assertSame(4096, $logger->imageBuildMemory());

        $logger->recordImageBuildMemory(8192);
        $this->assertSame(8192, $logger->imageBuildMemory());
        $logger->finish(DeployLogger::STATUS_SUCCESS);
    }

    public function test_the_next_deploy_starts_without_the_figure(): void
    {
        $username = $this->username();
        $first = DeployLogger::start($username);
        $first->recordImageBuildMemory(4096);
        $first->finish(DeployLogger::STATUS_FAILED, 'The build ran out of memory.');

        $this->assertNull($first->imageBuildMemory(), 'forgotten when the deploy closes');
        $second = DeployLogger::start($username);
        $this->assertNull($second->imageBuildMemory());
        $second->finish(DeployLogger::STATUS_SUCCESS);
    }
}
