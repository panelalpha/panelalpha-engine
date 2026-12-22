<?php

namespace Tests\Integration\System\Project;

use App\Models\User;
use App\System;
use App\System\Project;
use App\System\Services\Webserver;
use Symfony\Component\Process\Process;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * fixPermissions() hands the whole home to the account; a container account's
 * inner Docker store stays the inner daemon's.
 */
class FixPermissionsHandOverTest extends TestCase
{
    use InMemoryDatabase;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->home = sys_get_temp_dir() . '/pa-fix-perms-' . bin2hex(random_bytes(6)) . '/live';
        mkdir($this->home, 0777, true);
        putenv('PA_ROOT_LOCAL_ROOTS=' . json_encode(['homes' => dirname($this->home)]));
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        exec('rm -rf ' . escapeshellarg(dirname($this->home)));
        parent::tearDown();
    }

    public function test_a_classic_account_gets_its_whole_home(): void
    {
        $commands = $this->fixPermissions(['UID' => 1001, 'GID' => 1001]);

        $this->assertContains(sprintf('find %s -mindepth 1 -exec chown -h 1001:1001 {} +', $this->home), $commands);
    }

    public function test_a_container_account_keeps_its_docker_tree_out(): void
    {
        $commands = $this->fixPermissions(['UID' => 1001, 'GID' => 1001, 'template' => 'dind']);

        $this->assertContains(sprintf(
            'find %s -mindepth 1 -not ( -path %s -prune ) -exec chown -h 1001:1001 {} +',
            $this->home,
            $this->home . '/docker/*',
        ), $commands);
    }

    /** The vhosts of a LiteSpeed host name a file at the top of the home, which the hand-over has just given away. */
    public function test_the_prepend_the_vhosts_name_is_written_again_after_the_home_is_handed_over(): void
    {
        $commands = $this->fixPermissions(['UID' => 1001, 'GID' => 1001]);

        $handedOver = array_search(sprintf('find %s -mindepth 1 -exec chown -h 1001:1001 {} +', $this->home), $commands, true);
        $this->assertGreaterThan($handedOver, array_search('prepend of live', $commands, true));
    }

    /**
     * @param array<string, mixed> $details
     *
     * @return list<string>
     */
    private function fixPermissions(array $details): array
    {
        $record = new \ArrayObject();
        $webserver = $this->createStub(Webserver::class);
        $webserver->method('keepCookieIsolationPrepend')->willReturnCallback(
            static fn (User $user) => $record->append('prepend of ' . $user->username)
        );
        $system = new class ($record, $webserver) extends System {
            public function __construct(private \ArrayObject $record, private Webserver $webserver)
            {
            }

            public function webserver(): Webserver
            {
                return $this->webserver;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->record[] = is_array($cmd) ? implode(' ', LocalRoot::plain($cmd)) : $cmd;

                return new Process(['true']);
            }
        };
        $model = $this->makeUser('live', $details);

        (new class ($system, $model, $this->home) extends Project {
            public function __construct(System $system, User $model, private string $home)
            {
                parent::__construct($system, $model);
            }

            public function homeDirPath(): string
            {
                return $this->home;
            }
        })->fixPermissions();

        return $record->getArrayCopy();
    }
}
