<?php

namespace Tests\Unit\System\Project\Backup;

use App\Lib\Backup\ArchivePriority;
use App\Models\Setting;
use App\Models\User;
use App\Support\JobDeadline;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Backup\AccountConfig;
use App\System\Project\Backup\HomeFiles;
use App\System\Project\Backup\ProjectFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A backup asks the root broker for its `tar` at the priority the settings ask
 * for, and for the plain archive when they ask for nothing.
 */
class BackupArchivePriorityTest extends TestCase
{
    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    /** tar runs in the root broker, so the priority travels as two of its values. */
    public function test_the_home_and_project_tars_run_at_the_configured_priority(): void
    {
        self::store('10', '3');

        $this->assertSame([
            ['/usr/local/lib/panelalpha/pa-root', '--host', 'files.createArchiveAtPriority', '--', '/home/alice', '/tmp/project.tar.gz', '10', '3', 'project'],
            ['/usr/local/lib/panelalpha/pa-root', '--host', 'files.createArchiveAtPriority', '--', '/home/alice', '/tmp/home.tar.gz', '10', '3', '.', './.incoming', './.pre-push'],
        ], $this->tarsOfBothArchives());
    }

    /**
     * Every way an engine can ask for nothing: never set, empty, and values
     * that are ignored.
     *
     * @return array<string, array{?string, ?string}>
     */
    public static function unsetPriorities(): array
    {
        return [
            'never set' => [null, null],
            'empty' => ['', ''],
            'values out of range' => ['20', '1'],
            'words' => ['low', 'idle'],
        ];
    }

    #[DataProvider('unsetPriorities')]
    public function test_an_engine_that_asks_for_nothing_asks_the_broker_exactly_as_it_always_did(?string $nice, ?string $ioniceClass): void
    {
        self::store($nice, $ioniceClass);

        $this->assertSame([
            ['/usr/local/lib/panelalpha/pa-root', '--host', 'files.createArchive', '--', '/home/alice', '/tmp/project.tar.gz', 'project'],
            ['/usr/local/lib/panelalpha/pa-root', '--host', 'files.createArchive', '--', '/home/alice', '/tmp/home.tar.gz', '.', './.incoming', './.pre-push'],
        ], $this->tarsOfBothArchives());
    }

    public function test_the_account_config_tar_leaves_out_deploy_scratch_cron_logs_and_the_tunnel_token(): void
    {
        $system = $this->recordingSystem();

        (new AccountConfig($this->projectOf($system), JobDeadline::startingNow()))->archive('/tmp/panelalpha.tar.gz');

        $this->assertSame([[
            '/usr/local/lib/panelalpha/pa-root', '--host', 'files.createArchive', '--', '/home/alice', '/tmp/panelalpha.tar.gz',
            '.panelalpha', '.panelalpha/archives', '.panelalpha/archive-extract-*', '.panelalpha/cron', '.panelalpha/cloudflared.env',
        ]], $system->ran);
    }

    private static function store(?string $nice, ?string $ioniceClass): void
    {
        Setting::setRuntimeSettings([
            ArchivePriority::SETTING_NICE => $nice,
            ArchivePriority::SETTING_IONICE_CLASS => $ioniceClass,
        ]);
    }

    /** @return list<list<string>> */
    private function tarsOfBothArchives(): array
    {
        $system = $this->recordingSystem();
        $project = $this->projectOf($system);
        $deadline = JobDeadline::startingNow();

        (new ProjectFiles($project, $deadline))->archive('/tmp/project.tar.gz');
        (new HomeFiles($project, $deadline))->archive('/tmp/home.tar.gz');

        return $system->ran;
    }

    private function recordingSystem(): System
    {
        return new class extends System
        {
            /** @var list<list<string>> */
            public array $ran = [];

            public function __construct() {}

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->ran[] = (array) $cmd;

                return new class extends Process
                {
                    public function __construct()
                    {
                        parent::__construct([]);
                    }

                    public function isSuccessful(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }

    private function projectOf(System $system): ProjectAggregate
    {
        $user = new User;
        $user->username = 'alice';

        return new ProjectAggregate($system, $user);
    }
}
