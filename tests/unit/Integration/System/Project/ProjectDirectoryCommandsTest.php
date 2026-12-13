<?php

namespace Tests\Integration\System\Project;

use App\Models\User;
use App\System;
use App\System\Project;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;

/**
 * The home and engine directories are created and removed with argv, so a
 * path the shell would split or interpret reaches the root broker as one value.
 * `.wp-cli` is made on classic hosting's first WP-CLI run, so a project that never runs WP-CLI has none.
 */
class ProjectDirectoryCommandsTest extends TestCase
{
    private const USERNAME = 'a b;touch pwned';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/pa-project-dirs-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/homes/' . self::USERNAME, 0700, true);
        mkdir($this->root . '/engine/users/' . self::USERNAME, 0700, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    /**
     * The home is made with the engine's trace in one step: made apart, a create stopped between them left a home no
     * orphan tool frees.
     */
    public function test_creating_the_directories_passes_each_path_as_one_argument(): void
    {
        $system = $this->system();

        $this->project($system)->createDirectories();

        $home = $this->root . '/homes/' . self::USERNAME;
        $this->assertSame([
            [LocalRoot::CLIENT, 'files.makeDirectories', '--', $home . '/.panelalpha'],
            [LocalRoot::CLIENT, 'files.changeOwner', '--', 'root:root', $home],
            [LocalRoot::CLIENT, 'files.changeMode', '--', '700', $home . '/.panelalpha'],
            [LocalRoot::CLIENT, 'files.makeDirectories', '--', $this->root . '/engine/users/' . self::USERNAME],
            [LocalRoot::CLIENT, 'files.changeOwnerRecursively', '--', 'www-data:www-data', $this->root . '/engine/users/' . self::USERNAME],
        ], $system->commands);
    }

    public function test_a_container_project_gets_no_wp_cli_directory(): void
    {
        $system = $this->system();

        $this->project($system, ['template' => 'dind'])->createDirectories();

        $home = $this->root . '/homes/' . self::USERNAME;
        $this->assertSame([
            [LocalRoot::CLIENT, 'files.makeDirectories', '--', $home . '/.panelalpha'],
            [LocalRoot::CLIENT, 'files.changeOwner', '--', 'root:root', $home],
            [LocalRoot::CLIENT, 'files.changeMode', '--', '700', $home . '/.panelalpha'],
            [LocalRoot::CLIENT, 'files.makeDirectories', '--', $this->root . '/engine/users/' . self::USERNAME],
            [LocalRoot::CLIENT, 'files.changeOwnerRecursively', '--', 'www-data:www-data', $this->root . '/engine/users/' . self::USERNAME],
        ], $system->commands);
    }

    public function test_the_first_wp_cli_run_on_classic_hosting_makes_its_directory(): void
    {
        $system = $this->system();

        try {
            $this->project($system)->runWpCli(['core', 'version']);
        } catch (\Throwable) {
        }

        $this->assertSame([LocalRoot::CLIENT, 'files.makeDirectories', '--', $this->root . '/homes/' . self::USERNAME . '/.wp-cli'], $system->commands[0] ?? null);
    }

    public function test_a_wp_cli_run_leaves_an_existing_directory_alone(): void
    {
        mkdir($this->root . '/homes/' . self::USERNAME . '/.wp-cli');
        $system = $this->system();

        try {
            $this->project($system)->runWpCli(['core', 'version']);
        } catch (\Throwable) {
        }

        $this->assertNotContains([LocalRoot::CLIENT, 'files.makeDirectories', '--', $this->root . '/homes/' . self::USERNAME . '/.wp-cli'], $system->commands);
    }

    public function test_the_first_wp_cli_run_hands_the_directory_it_makes_to_the_account(): void
    {
        $system = $this->system();

        try {
            $this->project($system, ['UID' => 1002, 'GID' => 1003])->runWpCli(['core', 'version']);
        } catch (\Throwable) {
        }

        $wpCli = $this->root . '/homes/' . self::USERNAME . '/.wp-cli';
        $this->assertSame([
            [LocalRoot::CLIENT, 'files.makeDirectories', '--', $wpCli],
            [LocalRoot::CLIENT, 'files.changeOwnerRecursively', '--', '1002:1003', $wpCli],
        ], array_slice($system->commands, 0, 2));
    }

    public function test_a_wp_cli_directory_an_earlier_run_left_to_root_is_handed_to_the_account(): void
    {
        $wpCli = $this->root . '/homes/' . self::USERNAME . '/.wp-cli';
        mkdir($wpCli);
        if (fileowner($wpCli) === 1002) {
            $this->markTestSkipped('This process runs as the account the test hands it to.');
        }
        $system = $this->system();

        try {
            $this->project($system, ['UID' => 1002, 'GID' => 1003])->runWpCli(['core', 'version']);
        } catch (\Throwable) {
        }

        $this->assertSame([LocalRoot::CLIENT, 'files.changeOwnerRecursively', '--', '1002:1003', $wpCli], $system->commands[0] ?? null);
    }

    public function test_a_wp_cli_directory_the_account_owns_is_left_alone(): void
    {
        $wpCli = $this->root . '/homes/' . self::USERNAME . '/.wp-cli';
        mkdir($wpCli);
        if (!@chown($wpCli, 1002) || !@chgrp($wpCli, 1003)) {
            $this->markTestSkipped('Needs to run as root to hand a directory to another user.');
        }
        $system = $this->system();

        try {
            $this->project($system, ['UID' => 1002, 'GID' => 1003])->runWpCli(['core', 'version']);
        } catch (\Throwable) {
        }

        $this->assertSame([], array_filter(
            $system->commands,
            static fn ($command): bool => is_array($command) && str_contains(implode(' ', $command), '.wp-cli'),
        ));
    }

    public function test_deleting_the_directories_passes_each_path_as_one_argument(): void
    {
        $system = $this->system();

        $this->project($system)->tearDownLinuxIsolation();

        $this->assertSame([
            [LocalRoot::CLIENT, 'files.removeTree', '--', $this->root . '/homes/' . self::USERNAME],
            [LocalRoot::CLIENT, 'files.removeTree', '--', $this->root . '/engine/users/' . self::USERNAME],
        ], $system->commands);
    }

    /** @param array<string, string> $details */
    private function project(System $system, array $details = []): Project
    {
        $user = new User();
        $user->username = self::USERNAME;
        $user->setDetails($details);

        return new Project($system, $user);
    }

    private function system(): DirectoryRecordingSystem
    {
        return new DirectoryRecordingSystem($this->root);
    }
}

/** @internal */
final class DirectoryRecordingSystem extends System
{
    /** @var list<string|list<string>> */
    public array $commands = [];

    public function __construct(private string $root)
    {
    }

    public function engineDirPath(): string
    {
        return $this->root . '/engine';
    }

    public function homesDirPath(): string
    {
        return $this->root . '/homes';
    }

    public function isUidExists(string $username): bool
    {
        return false;
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        $this->commands[] = $cmd;

        return '';
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $this->commands[] = $cmd;

        return FakeProcess::ok();
    }
}
