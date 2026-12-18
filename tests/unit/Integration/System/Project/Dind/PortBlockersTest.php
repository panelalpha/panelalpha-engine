<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User;
use App\System;
use App\System\Project\Dind;
use App\System\Project\Dind\PortBlockers;
use App\System\Project\Dind\ShellOperations;
use Tests\TestCase;
use Tests\Support\AccountStack;

/**
 * The reported failure: a container the project left behind still publishes
 * 8080, so every start fails with "port is already allocated". The project's
 * own containers are removed; another project's, or one a person started, stay
 * and are named.
 */
class PortBlockersTest extends TestCase
{
    /** @var list<string> every command the account ran, in order */
    private array $ran = [];

    /**
     * @param  ?string  $config  `compose config`'s answer; null makes compose refuse
     * @param  array<int, string>  $holders  port => `docker ps --all --filter publish=` lines
     */
    private function blockers(?string $config, array $holders = []): PortBlockers
    {
        $ran = &$this->ran;
        $system = new class($ran, $config, $holders) extends System
        {
            /**
             * @param  list<string>  $ran
             * @param  array<int, string>  $holders
             */
            public function __construct(
                private array &$ran,
                private ?string $config,
                private array $holders,
            ) {}

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $line = is_array($cmd) ? implode(' ', $cmd) : $cmd;
                $this->ran[] = $line;
                if (str_contains($line, 'config')) {
                    return $this->config ?? throw new \RuntimeException('compose file is invalid');
                }
                if (preg_match('/publish=(\d+)/', $line, $m) === 1) {
                    return $this->holders[(int) $m[1]] ?? '';
                }

                return '';
            }
        };

        $dind = $this->createStub(Dind::class);
        $dind->method('system')->willReturn($system);
        $dind->method('username')->willReturn('acme');
        $dind->method('homeDirPath')->willReturn('/home/acme');
        $dind->method('userAppDirPath')->willReturn('/home/acme/project');
        $dind->method('userModel')->willReturn(new User);
        $dind->method('shell')->willReturnCallback(fn (): ShellOperations => new ShellOperations($dind));
        $dind->method('userAppCompose')->willReturnCallback(fn () => AccountStack::compose('acme'));

        return new PortBlockers($dind);
    }

    private function removedCommands(): array
    {
        return array_values(array_filter(
            $this->ran,
            static fn (string $l): bool => str_contains($l, "'rm'") && str_contains($l, "'-f'")
        ));
    }

    public function test_the_projects_own_container_holding_the_port_is_removed(): void
    {
        $removed = $this->blockers('{"name":"project"}', [
            8080 => "aaa111\tproject-app-1\texited\tapp\tproject\n",
        ])->free(8080);

        $this->assertSame(
            ['Removed the container project-app-1 (exited), which still held port 8080'],
            $removed
        );
        $this->assertCount(1, $this->removedCommands());
        $this->assertStringContainsString("'rm'", $this->removedCommands()[0]);
        $this->assertStringContainsString('aaa111', $this->removedCommands()[0]);
    }

    /** A second copy a redeploy left runs as `<name>-next`, and is this project's too. */
    public function test_the_second_copy_of_a_redeploy_is_removed(): void
    {
        $this->assertSame(
            ['Removed the container project-next-app-1 (dead), which still held port 8080'],
            $this->blockers('{"name":"project"}', [
                8080 => "bbb222\tproject-next-app-1\tdead\tapp\tproject-next\n",
            ])->free(8080)
        );
    }

    /**
     * The reported failure: the compose file now names its stack `h25l1stack`, and the stack the project ran before as
     * `project`, from the same checkout directory, still held 8080. It is this project's, so it goes.
     */
    public function test_the_projects_stack_under_its_earlier_compose_name_is_removed(): void
    {
        $this->assertSame(
            ['Removed the container project-app-1 (running), which still held port 8080'],
            $this->blockers('{"name":"h25l1stack"}', [
                8080 => "eee555	project-app-1	running	app	project	/home/acme/project
",
            ])->free(8080)
        );
        $this->assertCount(1, $this->removedCommands());
        $this->assertStringContainsString('eee555', $this->removedCommands()[0]);
    }

    /** Started from elsewhere, or with no compose project at all, a container in that directory is not the stack's. */
    public function test_a_container_from_another_directory_or_without_a_compose_project_stays(): void
    {
        $blockers = $this->blockers('{"name":"h25l1stack"}', [
            8080 => "fff666	tools-app-1	running	app	tools	/home/acme/tools
"
                ."ggg777	manual	running			/home/acme/project
",
        ]);

        $this->assertSame([], $blockers->free(8080));
        $this->assertSame([], $this->removedCommands());
    }

    /** Another project's container, or one with no compose labels, is someone else's. */
    public function test_a_container_the_project_does_not_own_is_left_alone(): void
    {
        $blockers = $this->blockers('{"name":"project"}', [
            8080 => "ccc333\tmanual-nginx\trunning\t\t\nddd444\tother-app-1\trunning\tapp\tother\n",
        ]);

        $this->assertSame([], $blockers->free(8080));
        $this->assertSame([], $this->removedCommands());
        $this->assertSame(['name' => 'manual-nginx', 'service' => '', 'project' => ''], $blockers->holderOf(8080));
    }

    /** Docker's own placeholder for an unset label is read as no label too. */
    public function test_a_holder_with_placeholder_labels_is_named(): void
    {
        $this->assertSame(
            ['name' => 'manual-nginx', 'service' => '', 'project' => ''],
            $this->blockers(null, [8080 => "ccc333\tmanual-nginx\trunning\t<none>\t<none>\n"])->holderOf(8080)
        );
    }

    /** An unreadable run file says nothing about what is this project's, so nothing goes. */
    public function test_nothing_is_removed_when_compose_cannot_read_the_run_file(): void
    {
        $this->assertSame([], $this->blockers(null, [8080 => "aaa111\tproject-app-1\texited\tapp\tproject\n"])->free(8080));
        $this->assertSame([], $this->removedCommands());
        $this->assertCount(1, $this->ran, 'only `compose config` ran: no port was asked about');
    }

    public function test_the_holder_of_a_port_is_named_when_there_is_one(): void
    {
        $this->assertSame(
            ['name' => 'project-app-1', 'service' => 'app', 'project' => 'project'],
            $this->blockers(null, [8080 => "aaa111\tproject-app-1\trunning\tapp\tproject\n"])->holderOf(8080)
        );
        $this->assertNull($this->blockers(null)->holderOf(8080));
    }
}
