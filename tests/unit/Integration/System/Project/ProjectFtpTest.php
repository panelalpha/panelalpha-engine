<?php

namespace Tests\Integration\System\Project;

use App\Models\User as ModelsUser;
use App\System;
use App\System\Filesystem;
use App\System\Privileged;
use App\System\Project;
use App\System\Project\Ftp;
use App\System\Services\PureFtpd;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class ProjectFtpTest extends TestCase
{
    private string $tmpRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpRoot = sys_get_temp_dir() . '/pa-project-ftp-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/home/alice/public_html', 0777, true);
        file_put_contents($this->tmpRoot . '/docker-compose.yml', "services: {}\n");
        putenv('PA_ROOT_LOCAL_ROOTS=' . json_encode(['engine' => $this->tmpRoot, 'homes' => $this->tmpRoot . '/home']));
    }

    protected function tearDown(): void
    {
        putenv('PA_ROOT_LOCAL_ROOTS');
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_project_ftp_returns_collaborator(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $this->assertInstanceOf(Ftp::class, $project->ftp());
    }

    public function test_create_runs_useradd_with_uid_and_container_path(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->create('ftp@example.com', 'secret', '/public_html', 256);

        $this->assertGreaterThanOrEqual(2, count($system->requests));
        $this->assertSame([
            LocalRoot::CLIENT, '--env', 'PA_FTP_PASSWORD', 'compose.ftpAddUser', '--', $this->composeFile(),
            'ftp@example.com', '1001', '1001', '/home/ftpuser/alice/./public_html', '256',
        ], $system->requests[0]);
        $this->assertNotContains('secret', $system->requests[0], 'the password is on a command line');
        $this->assertSame(['PA_FTP_PASSWORD' => 'secret'], $system->envJournal[0]);
        $this->assertSame(['compose.ftpAddUser', 'compose.ftpMakeDatabase'], $system->actions());
    }

    /**
     * pure-ftpd counts usage in `/.ftpquota` of the chroot and makes it as the account; the project
     * home is root's, so the engine makes it for an account with the whole home.
     */
    public function test_a_quota_on_the_whole_home_makes_the_counter_pure_ftpd_cannot_make(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->create('ftp@example.com', 'secret', '/', 1);

        $this->assertSame([[$this->tmpRoot.'/home/alice/.ftpquota', '', '1001:1001', '0600']], $system->written);
    }

    public function test_no_counter_is_made_without_a_quota_in_a_sub_directory_or_over_one_that_counts_already(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->create('a@example.com', 'secret', '/', null);
        $project->ftp()->create('b@example.com', 'secret', '/public_html', 5);
        file_put_contents($this->tmpRoot.'/home/alice/.ftpquota', "3 4096\n");
        $project->ftp()->keepQuotaCounter('/', 5);

        $this->assertSame([], $system->written);
        $this->assertSame("3 4096\n", file_get_contents($this->tmpRoot.'/home/alice/.ftpquota'));
    }

    /** The client cannot delete `.ftpquota` over FTP (553), so the directory could not be removed. */
    public function test_forgetting_the_counter_removes_it_as_the_account_and_leaves_the_home_alone(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->forgetQuotaCounter('/public_html');
        $project->ftp()->forgetQuotaCounter('/');

        $this->assertSame(
            [implode(' ', Privileged::accountFiles(1001, 1001)->removeIfExists($this->tmpRoot.'/home/alice/public_html/.ftpquota'))],
            $system->processJournal,
        );
    }

    public function test_a_login_created_meanwhile_is_refused_as_the_check_refuses_it(): void
    {
        $system = $this->recordingSystem(userExistsExitCode: 0, addUserError: 'Error. Account already exists');
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        try {
            $project->ftp()->create('race@example.com', 'secret', '/public_html', null);
            $this->fail('a login that exists should be refused');
        } catch (ValidationException $e) {
            $this->assertSame(['user' => ['User already exists.']], $e->errors());
        }
        $this->assertSame(['compose.ftpAddUser', 'compose.ftpShowUser'], $system->actions());
    }

    public function test_an_add_that_fails_for_another_reason_keeps_its_own_failure(): void
    {
        $system = $this->recordingSystem(userExistsExitCode: 16, addUserError: 'pure-ftpd is not running');
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $this->expectExceptionMessage('pure-ftpd is not running');

        $project->ftp()->create('race@example.com', 'secret', '/public_html', null);
    }

    /**
     * pure-ftpd chroots to the part before `/./` at every login. Chrooted to the directory itself, the tenant swapped it
     * for a symlink to `/` and the account read the ftp container and every other home: the chroot is the
     * root-owned project home, and the directory is entered inside it.
     */
    public function test_an_account_is_chrooted_to_the_project_home_and_enters_its_directory_inside_it(): void
    {
        mkdir($this->tmpRoot . '/home/alice/example.com/d3', 0777, true);
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->create('sub@example.com', 'secret', '/example.com/d3/', null);
        $project->ftp()->create('all@example.com', 'secret', '/', null);

        $homes = array_map(
            static fn (array $request): string => $request[9],
            array_values(array_filter($system->requests, static fn (array $r): bool => LocalRoot::action($r) === 'compose.ftpAddUser')),
        );
        $this->assertSame(['/home/ftpuser/alice/./example.com/d3', '/home/ftpuser/alice'], $homes);
    }

    public function test_create_rejects_missing_directory(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $this->expectException(ValidationException::class);
        $project->ftp()->create('ftp@example.com', 'secret', '/missing', null);
    }

    public function test_update_changes_password_quota_and_mkdb(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $this->assertTrue($project->ftp()->update('ftp@example.com', 'newpass', 128));

        // A session logged in with the old password kept uploading; it ends after the new one is in place.
        $this->assertSame(
            ['compose.ftpShowUser', 'compose.ftpSetPassword', 'compose.ftpSetQuota', 'compose.ftpMakeDatabase', 'compose.ftpKillSessions'],
            $system->actions(),
        );
        $this->assertSame(
            [LocalRoot::CLIENT, 'compose.ftpKillSessions', '--', $this->composeFile(), '1001'],
            $system->requests[4],
        );
        $this->assertNotContains('newpass', $system->requests[1], 'the password is on a command line');
        $this->assertSame(['PA_FTP_PASSWORD' => 'newpass'], $system->envJournal[0]);
        $this->assertSame(
            [LocalRoot::CLIENT, 'compose.ftpSetQuota', '--', $this->composeFile(), 'ftp@example.com', '128'],
            $system->requests[2],
        );
    }

    public function test_update_skips_passwd_when_password_null(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $this->assertTrue($project->ftp()->update('ftp@example.com', null, null));

        $this->assertSame(['compose.ftpShowUser', 'compose.ftpSetQuota', 'compose.ftpMakeDatabase'], $system->actions());
        $this->assertSame(
            [LocalRoot::CLIENT, 'compose.ftpSetQuota', '--', $this->composeFile(), 'ftp@example.com', ''],
            $system->requests[1],
        );
    }

    public function test_delete_removes_existing_user_and_reloads(): void
    {
        $system = $this->recordingSystem(userExistsExitCode: 0);
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->delete('ftp@example.com');

        $this->assertSame(
            ['compose.ftpShowUser', 'compose.ftpDeleteUser', 'compose.ftpTouchPasswordFile', 'compose.ftpMakeDatabase',
                'compose.ftpKillSessions'],
            $system->actions(),
        );
        $this->assertSame(
            [LocalRoot::CLIENT, 'compose.ftpDeleteUser', '--', $this->composeFile(), 'ftp@example.com'],
            $system->requests[1],
        );
        // A session opened before the delete kept reading and writing: it ends after the reload.
        $this->assertSame(
            [LocalRoot::CLIENT, 'compose.ftpKillSessions', '--', $this->composeFile(), '1001'],
            $system->requests[4],
        );
    }

    public function test_a_delete_looks_the_login_up_while_holding_the_lock_its_userdel_takes(): void
    {
        // Two deletes of one account at once both saw the login and the second userdel failed: a 500.
        $system = $this->recordingSystem(userExistsExitCode: 0);
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->delete('ftp@example.com');

        $this->assertSame([true], $system->lookupsHoldingTheLock);
        $this->assertContains('compose.ftpDeleteUser', $system->actions());
    }

    public function test_delete_skips_userdel_when_missing_but_still_reloads(): void
    {
        $system = $this->recordingSystem(userExistsExitCode: 16);
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->delete('missing@example.com');

        $this->assertSame(
            ['compose.ftpShowUser', 'compose.ftpTouchPasswordFile', 'compose.ftpMakeDatabase'],
            $system->actions(),
        );
    }

    public function test_delete_many_reloads_once(): void
    {
        $system = $this->recordingSystem(userExistsExitCode: 0);
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        $project->ftp()->deleteMany(['a@example.com', 'b@example.com']);

        $actions = $system->actions();

        $this->assertSame(2, count(array_keys($actions, 'compose.ftpDeleteUser', true)));
        $this->assertSame(1, count(array_keys($actions, 'compose.ftpTouchPasswordFile', true)));
        $this->assertSame(1, count(array_keys($actions, 'compose.ftpMakeDatabase', true)));
        $this->assertSame('compose.ftpKillSessions', end($actions));
    }

    public function test_disk_usage_of_a_dind_account_leaves_out_the_inner_daemon_data(): void
    {
        $system = $this->recordingSystem(duOutput: "42\t/home/alice/public_html\n");
        $project = new Project($system, $this->userModel('alice', 1001, 1001, 'dind'));

        $this->assertSame('42', $project->ftp()->diskUsage('/public_html'));
        $home = $this->tmpRoot.'/home/alice';
        $this->assertContains(
            Privileged::accountFiles(1001, 1001)->diskUsageInMegabytes($home.'/public_html', $home.'/docker'),
            $system->requests
        );
        $this->assertContains('du -shm --exclude='.$home.'/docker -- '.$home.'/public_html', $system->execJournal);
    }

    public function test_disk_usage_of_a_php_hosting_account_counts_its_docker_directory(): void
    {
        $system = $this->recordingSystem(duOutput: "42\t/home/alice/public_html\n");
        $project = new Project($system, $this->userModel('alice', 1001, 1001, 'php'));

        $this->assertSame('42', $project->ftp()->diskUsage('/public_html'));
        $home = $this->tmpRoot.'/home/alice';
        $this->assertContains(
            Privileged::accountFiles(1001, 1001)->diskUsageInMegabytes($home.'/public_html'),
            $system->requests
        );
        $this->assertContains('du -shm -- '.$home.'/public_html', $system->execJournal);
    }

    public function test_disk_usage_counts_what_the_account_can_read_when_a_folder_is_unreadable(): void
    {
        // A cache store another user owns, or the engine's root-only ~/.panelalpha, made every FTP call answer 500.
        $system = $this->recordingSystem(
            duOutput: "42\t/home/alice\n",
            duError: "du: cannot read directory '/home/alice/.panelalpha': Permission denied\n"
                ."du: cannot read directory '/home/alice/site/.lscache': Permission denied\n",
            duExitCode: 1,
        );
        $project = new Project($system, $this->userModel('alice', 1001, 1001, 'php'));

        $this->assertSame('42', $project->ftp()->diskUsage('/'));
    }

    public function test_disk_usage_still_fails_when_du_fails_for_another_reason(): void
    {
        $system = $this->recordingSystem(
            duOutput: "42\t/home/alice\n",
            duError: "du: cannot read directory '/home/alice/a': Permission denied\ndu: fts_read failed: Input/output error\n",
            duExitCode: 1,
        );
        $project = new Project($system, $this->userModel('alice', 1001, 1001, 'php'));

        $this->expectExceptionMessage('fts_read failed');
        $project->ftp()->diskUsage('/');
    }

    public function test_disk_usage_without_a_total_fails(): void
    {
        $system = $this->recordingSystem(
            duOutput: '',
            duError: "du: cannot access '/home/alice': Permission denied\n",
            duExitCode: 1,
        );
        $project = new Project($system, $this->userModel('alice', 1001, 1001, 'php'));

        $this->expectExceptionMessage('Permission denied');
        $project->ftp()->diskUsage('/');
    }

    /**
     * The FTP account list reads the disk usage of every account without making a directory deleted since the account
     * was made again.
     */
    public function test_disk_usage_of_a_missing_directory_is_zero_and_makes_nothing(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('alice', 1001, 1001));

        foreach (['/newdir/sub', '/./newdir', 'public_html/gone'] as $directory) {
            $this->assertSame('0', $project->ftp()->diskUsage($directory), $directory);
        }
        $this->assertSame([], $system->processJournal);
        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/home/alice/newdir');
        $this->assertDirectoryDoesNotExist($this->tmpRoot.'/home/alice/public_html/gone');
    }

    public function test_disk_usage_makes_nothing_for_the_home_itself(): void
    {
        $system = $this->recordingSystem();
        $project = new Project($system, $this->userModel('bob', 1002, 1002));

        $this->assertSame('0', $project->ftp()->diskUsage('/'));
        $this->assertSame([], $system->processJournal);
    }

    private function userModel(string $username, int $uid, int $gid, ?string $template = null): ModelsUser
    {
        $model = new ModelsUser();
        $model->username = $username;
        $model->setDetails([
            'UID' => $uid,
            'GID' => $gid,
            'template' => $template,
        ]);

        return $model;
    }

    /**
     * @return System&object{execJournal: list<string>, processJournal: list<string>, requests: list<list<string>>}
     */
    private function recordingSystem(
        int $userExistsExitCode = 0,
        string $duOutput = "0\tpath\n",
        ?string $addUserError = null,
        string $duError = '',
        int $duExitCode = 0,
    ): System {
        return new class ($this->tmpRoot, $userExistsExitCode, $duOutput, $addUserError, $duError, $duExitCode) extends System {
            /** @var list<string> */
            public array $execJournal = [];
            /** @var list<array<string, string>> */
            public array $envJournal = [];

            /** @var list<string> */
            public array $processJournal = [];

            /** @var list<list<string>> */
            public array $requests = [];

            /** @var list<array{string, string, ?string, ?string}> every writeFileReplacingPath: path, contents, owner, mode */
            public array $written = [];

            /** @var list<bool> whether this process held the pure-pw lock during each `pure-pw show` */
            public array $lookupsHoldingTheLock = [];

            public function __construct(
                private string $engineRoot,
                private int $userExistsExitCode,
                private string $duOutput,
                private ?string $addUserError,
                private string $duError,
                private int $duExitCode,
            ) {
            }

            public function engineDirPath(): string
            {
                return $this->engineRoot;
            }

            public function homesDirPath(): string
            {
                return $this->engineRoot . '/home';
            }

            public function composeFilePath(): string
            {
                return $this->engineRoot . '/docker-compose.yml';
            }

            public function ftp(): PureFtpd
            {
                return new PureFtpd($this);
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->requests[] = (array) $cmd;
                $line = is_array($cmd) ? implode(' ', LocalRoot::plain($cmd) ?: $cmd) : $cmd;
                $this->execJournal[] = $line;
                $this->envJournal[] = $env;
                if ($this->addUserError !== null && LocalRoot::action((array) $cmd) === 'compose.ftpAddUser') {
                    throw new \Exception($this->addUserError);
                }
                if (str_contains($line, 'du -shm')) {
                    return $this->duOutput;
                }

                return '';
            }

            /** @return list<string> */
            public function actions(): array
            {
                return array_map(static fn (array $argv): ?string => LocalRoot::action($argv), $this->requests);
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->requests[] = (array) $cmd;
                $this->processJournal[] = is_array($cmd) ? implode(' ', $cmd) : $cmd;
                if (is_array($cmd) && LocalRoot::action($cmd) === 'compose.ftpShowUser') {
                    $probe = @fopen('/tmp/panelalpha-pureftpd.lock', 'r');
                    $free = $probe === false || flock($probe, LOCK_EX | LOCK_NB);
                    if ($probe !== false) {
                        flock($probe, LOCK_UN);
                        fclose($probe);
                    }
                    $this->lookupsHoldingTheLock[] = ! $free;
                }

                if (is_array($cmd) && LocalRoot::action($cmd) === 'account.diskUsageInMegabytes') {
                    // du runs as a process: its total is on stdout also when it exits 1.
                    $this->execJournal[] = implode(' ', LocalRoot::plain($cmd));
                    $du = new Process(['sh', '-c', 'printf %s "$OUT"; printf %s "$ERR" >&2; exit "$CODE"']);
                    $du->run(null, ['OUT' => $this->duOutput, 'ERR' => $this->duError, 'CODE' => (string) $this->duExitCode]);

                    return $du;
                }

                if (is_array($cmd) && LocalRoot::action($cmd) === 'compose.ftpShowUser') {
                    return new class ($this->userExistsExitCode) extends Process {
                        public function __construct(private int $fakeExitCode)
                        {
                            parent::__construct(['true']);
                        }

                        public function run(?callable $callback = null, array $env = []): int
                        {
                            return $this->fakeExitCode;
                        }

                        public function getExitCode(): ?int
                        {
                            return $this->fakeExitCode;
                        }

                        public function getErrorOutput(): string
                        {
                            return '';
                        }
                    };
                }

                return Process::fromShellCommandline('true');
            }

            public function filesystem(): Filesystem
            {
                return new class ($this) extends Filesystem {
                    /** @param System&object{written: list<array{string, string, ?string, ?string}>} $recorder */
                    public function __construct(private System $recorder)
                    {
                        parent::__construct($recorder);
                    }

                    public function directoryExists(string $path): bool
                    {
                        return is_dir($path);
                    }

                    public function fileExists(string $path): bool
                    {
                        return is_file($path);
                    }

                    public function writeFileReplacingPath(string $path, string $contents, ?string $chown = null, ?string $chmod = null): void
                    {
                        $this->recorder->written[] = [$path, $contents, $chown, $chmod];
                    }
                };
            }
        };
    }

    private function composeFile(): string
    {
        return $this->tmpRoot . '/docker-compose.yml';
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path . '/' . $item;
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}
