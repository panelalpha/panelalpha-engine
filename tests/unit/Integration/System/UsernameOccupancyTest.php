<?php

namespace Tests\Integration\System;

use App\System;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;

class UsernameOccupancyTest extends TestCase
{
    public function test_rejects_a_legal_name_when_the_uid_already_exists(): void
    {
        $system = new class extends System {
            public function isUidExists(string $username): bool
            {
                return true;
            }
        };

        $this->assertFalse($system->isUsernameAvailable('alice'));
    }

    /**
     * A leftover container named like the account let the create through and
     * failed it in `preparing` on Compose's name conflict.
     */
    public function test_rejects_a_legal_name_a_host_container_already_has(): void
    {
        $system = new class extends System {
            /** @var list<list<string>> */
            public array $ran = [];

            public function isUidExists(string $username): bool
            {
                return false;
            }

            public function isGroupExists(string $name): bool
            {
                return false;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->ran[] = $cmd;

                return UsernameOccupancyTest::finished("alice\n");
            }
        };

        $this->assertFalse($system->isUsernameAvailable('alice'));
        $this->assertSame('docker.containerNamed', LocalRoot::action($system->ran[0]));
        $this->assertSame(['alice'], LocalRoot::values($system->ran[0]));
    }

    /**
     * A host group with no account of the name (`admin`, `www`) passed the check, and the create then died in `useradd -U`:
     * "group admin exists - if you want to add this user to that group, use -g".
     */
    public function test_rejects_a_legal_name_only_a_host_group_has(): void
    {
        $system = new class extends System {
            /** @var list<string> */
            public array $asked = [];

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $action = LocalRoot::action((array) $cmd);
                $this->asked[] = $action;

                return match ($action) {
                    'users.uid' => FakeProcess::failed("id: 'admin': no such user"),
                    'users.group' => FakeProcess::ok("admin:x:1001:\n"),
                    default => UsernameOccupancyTest::finished(''),
                };
            }
        };

        $this->assertSame([System::HOLDER_GROUP], $system->usernameHolders('admin'));
        $this->assertFalse($system->isUsernameAvailable('admin'));
        $this->assertContains('users.group', $system->asked);
    }

    /** `getent` exits 2 for a group that does not exist. */
    public function test_getent_finding_no_group_is_a_free_name(): void
    {
        $system = new class extends System {
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return match (LocalRoot::action((array) $cmd)) {
                    'users.uid' => FakeProcess::failed("id: 'alice': no such user"),
                    'users.group' => FakeProcess::failed('', 2),
                    default => UsernameOccupancyTest::finished(''),
                };
            }
        };

        $this->assertFalse($system->isGroupExists('alice'));
        $this->assertSame([], $system->usernameHolders('alice'));
    }

    /** A killed or refused lookup is not read as "no group". */
    public function test_a_group_lookup_that_did_not_answer_is_not_a_free_name(): void
    {
        $system = new class extends System {
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::failed('pa-root: refused: the group database is not readable', 77);
            }
        };

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage("did not answer whether the group 'alice' exists (exit code 77)");
        $system->isGroupExists('alice');
    }

    public function test_a_name_no_container_has_is_not_taken(): void
    {
        $system = new class extends System {
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return UsernameOccupancyTest::finished('');
            }
        };

        $this->assertFalse($system->isContainerNameTaken('alice'));
    }

    /** A host the broker cannot enter answered nothing, so the name is not known to be free. */
    public function test_a_host_namespace_refusal_is_not_a_free_name(): void
    {
        $system = new class extends System {
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::failed('pa-root: cannot enter the host\'s namespaces: Operation not permitted');
            }
        };

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('pa-root: cannot enter the host\'s namespaces: Operation not permitted');
        $system->isUsernameAvailable('alice');
    }

    /** `id -u` saying there is no such user is an answer, not a broken hop. */
    public function test_id_saying_the_user_does_not_exist_is_a_free_name(): void
    {
        $system = new class extends System {
            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return FakeProcess::failed("id: 'alice': no such user");
            }
        };

        $this->assertFalse($system->isUidExists('alice'));
        $this->assertTrue($system->isUsernameAvailable('alice'));
    }

    /** A process that already ran and printed $stdout, without running anything. */
    public static function finished(string $stdout): Process
    {
        return new class ($stdout) extends Process {
            public function __construct(private string $stdout)
            {
                parent::__construct(['true']);
            }

            public function isSuccessful(): bool
            {
                return true;
            }

            public function getOutput(): string
            {
                return $this->stdout;
            }
        };
    }
}
