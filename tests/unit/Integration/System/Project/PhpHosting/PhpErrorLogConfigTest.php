<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Lib\Project\PhpErrorLog;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;

class PhpErrorLogConfigTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir() . '/pa-php-error-log-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/engine/templates/user/default/project/php', 0777, true);
        file_put_contents($this->root . '/engine/templates/user/default/project/php/versions-available', "8.4\n8.3\n8.2\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_an_existing_project_gets_the_error_log_lines_and_an_account_owned_directory(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\nuser = 1001\n");
        $this->account('8.2', "max_execution_time = 600\n", "[www]\nuser = 1001\n");

        [$system, $project] = $this->hostingProject();
        (new PhpErrorLogConfig())->apply($project);

        foreach (['8.3', '8.2'] as $version) {
            $ini = $this->accountFile($version, 'default.ini');
            $this->assertStringContainsString("log_errors = On\nerror_log = /var/log/php/php_error.log\n", $ini);
            $pool = $this->accountFile($version, 'fpm/pool.d/www.conf');
            $this->assertStringContainsString("catch_workers_output = yes\ndecorate_workers_output = no\n", $pool);
        }

        $logDir = $this->root . '/engine/users/alice/log/php';
        $this->assertContains(Privileged::files()->makeDirectories($logDir), $system->commands);
        $this->assertContains(Privileged::files()->changeOwner('1001:1001', $logDir), $system->commands);
        $this->assertContains(Privileged::files()->changeMode('755', $logDir), $system->commands);
    }

    /** wp_mail() sets a From header and no envelope sender: msmtp took msmtprc's no-reply@localhost for every site. */
    public function test_an_existing_project_sends_with_its_from_header_as_the_envelope_sender(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        $this->account('8.2', "max_execution_time = 600\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);
        (new PhpErrorLogConfig())->apply($project);

        foreach (['8.3', '8.2'] as $version) {
            $ini = $this->accountFile($version, 'default.ini');
            $this->assertSame(1, substr_count($ini, "\n".PhpErrorLogConfig::SENDMAIL_PATH_LINE."\n"), $version);
        }
    }

    public function test_a_sendmail_path_the_project_sets_itself_is_kept(): void
    {
        $this->account('8.3', "sendmail_path = /usr/sbin/sendmail -t -i -f me@example.com\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $ini = $this->accountFile('8.3', 'default.ini');
        $this->assertSame(1, substr_count($ini, 'sendmail_path'));
        $this->assertStringContainsString("sendmail_path = /usr/sbin/sendmail -t -i -f me@example.com\n", $ini);
    }

    /** msmtp runs as the account, and the project's log directory is the engine's: every send printed a refusal. */
    public function test_msmtp_no_longer_logs_where_the_account_cannot_write(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        $msmtprc = $this->root . '/engine/users/alice/msmtp/msmtprc';
        mkdir(dirname($msmtprc), 0777, true);
        file_put_contents($msmtprc, "defaults\nauth           off\ntls            off\nlogfile        /var/log/msmtp.log\naccount default\nhost host.docker.internal\nport 25\nfrom no-reply@localhost\n");
        $inode = fileinode($msmtprc);
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $this->assertSame("defaults\nauth           off\ntls            off\naccount default\nhost host.docker.internal\nport 25\nfrom no-reply@localhost\n", file_get_contents($msmtprc));
        clearstatcache();
        $this->assertSame($inode, fileinode($msmtprc), 'the container mounts the file itself, so it is rewritten in place');
    }

    public function test_the_shipped_msmtprc_is_already_without_a_log_file(): void
    {
        $engine = dirname(__DIR__, 6);
        foreach (['user/default/project', 'user/dind/project', 'user-config'] as $dir) {
            $this->assertDoesNotMatchRegularExpression('/^\s*logfile\b/m', (string) file_get_contents("{$engine}/templates/{$dir}/msmtp/msmtprc"), $dir);
        }
    }

    public function test_php_8_4_gets_no_jit_buffer_and_older_versions_are_not_touched(): void
    {
        $this->account('8.4', "max_execution_time = 600\n", "[www]\n");
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);
        (new PhpErrorLogConfig())->apply($project);

        $this->assertSame(1, substr_count($this->accountFile('8.4', 'default.ini'), "\nopcache.jit_buffer_size = 0\n"));
        $this->assertStringNotContainsString('opcache.jit', $this->accountFile('8.3', 'default.ini'));
    }

    public function test_a_jit_buffer_the_project_sets_itself_is_kept(): void
    {
        $this->account('8.4', "opcache.jit_buffer_size = 128M\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $ini = $this->accountFile('8.4', 'default.ini');
        $this->assertStringContainsString("opcache.jit_buffer_size = 128M\n", $ini);
        $this->assertSame(1, substr_count($ini, 'opcache.jit_buffer_size'));
    }

    public function test_the_shipped_default_ini_of_every_version_is_already_complete(): void
    {
        $shipped = dirname(__DIR__, 6) . '/templates/user/default/project/php';
        foreach (['8.4', '8.3', '8.2'] as $version) {
            $this->account($version, (string) file_get_contents("{$shipped}/{$version}/default.ini"), "[www]\n");
        }
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        foreach (['8.4', '8.3', '8.2'] as $version) {
            $this->assertSame(file_get_contents("{$shipped}/{$version}/default.ini"), $this->accountFile($version, 'default.ini'), $version);
        }
    }

    public function test_applying_twice_does_not_repeat_a_directive(): void
    {
        $this->account('8.3', "log_errors = On\nerror_log = /var/log/php/php_error.log\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);
        (new PhpErrorLogConfig())->apply($project);

        $ini = $this->accountFile('8.3', 'default.ini');
        $this->assertSame(1, substr_count($ini, 'log_errors'));
        $this->assertSame(1, substr_count($ini, 'error_log'));
        $this->assertSame(1, substr_count($ini, 'user_ini.cache_ttl'));
        $pool = $this->accountFile('8.3', 'fpm/pool.d/www.conf');
        $this->assertSame(1, substr_count($pool, 'catch_workers_output'));
        $this->assertSame(1, substr_count($pool, 'decorate_workers_output'));
        $this->assertSame(1, substr_count($pool, 'user_ini.cache_ttl'));
    }

    /** A saved document root's user INI is read again within this window; a worker keeps its own copy for 5 minutes. */
    public function test_an_existing_project_gets_a_three_second_user_ini_cache(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\nuser = 1001\n");
        $this->account('8.2', "max_execution_time = 600\n", "[www]\nuser = 1001\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        foreach (['8.3', '8.2'] as $version) {
            $this->assertStringContainsString("user_ini.cache_ttl = 3\n", $this->accountFile($version, 'default.ini'), $version);
        }
    }

    /** A longer cache in the file is rewritten, not duplicated, so one edit cannot slow a saved setting down again. */
    public function test_a_longer_user_ini_cache_in_the_file_is_rewritten(): void
    {
        $this->account('8.3', "user_ini.cache_ttl = 60\nmax_execution_time = 600\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $ini = $this->accountFile('8.3', 'default.ini');
        $this->assertSame(1, substr_count($ini, 'user_ini.cache_ttl'));
        $this->assertStringStartsWith("user_ini.cache_ttl = 3\nmax_execution_time = 600\n", $ini);
    }

    /** For php-fpm the pool holds the value as an admin value, which a project's own ini cannot raise. */
    public function test_an_existing_project_gets_the_short_user_ini_cache_in_its_pool(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\nuser = 1001\n");
        $this->account('8.2', "max_execution_time = 600\n", "[www]\nuser = 1001\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        foreach (['8.3', '8.2'] as $version) {
            $this->assertStringContainsString(
                PhpErrorLogConfig::POOL_USER_INI_CACHE_TTL_LINE."\n",
                $this->accountFile($version, 'fpm/pool.d/www.conf'),
                $version
            );
        }
    }

    public function test_a_pool_that_carries_a_longer_user_ini_cache_is_rewritten(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\nphp_admin_value[user_ini.cache_ttl] = 300\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $pool = $this->accountFile('8.3', 'fpm/pool.d/www.conf');
        $this->assertSame(1, substr_count($pool, 'user_ini.cache_ttl'));
        $this->assertStringStartsWith("[www]\n".PhpErrorLogConfig::POOL_USER_INI_CACHE_TTL_LINE."\n", $pool);
    }

    /**
     * The image's php-fpm.conf waits 0 s on a reload, and a reload killed every busy worker (503) as a restart does.
     * The [global] section beside the pool is read with it.
     */
    public function test_each_version_with_a_pool_gets_a_reload_that_waits_for_busy_workers(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        $this->account('8.2', "max_execution_time = 600\n", "[www]\n");
        [, $project] = $this->hostingProject();

        $changed = (new PhpErrorLogConfig())->apply($project);

        foreach (['8.3', '8.2'] as $version) {
            $this->assertSame("[global]\nprocess_control_timeout = 30s\n", $this->accountFile($version, 'fpm/pool.d/panelalpha-global.conf'), $version);
        }
        $this->assertEqualsCanonicalizing(['8.3', '8.2'], $changed['pool']);
        $this->assertSame([], (new PhpErrorLogConfig())->apply($project)['pool'], 'a second run changes nothing');
    }

    public function test_a_changed_global_section_is_written_back_and_a_version_without_a_pool_gets_none(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        file_put_contents($this->root.'/engine/users/alice/php/8.3/fpm/pool.d/panelalpha-global.conf', "[global]\nprocess_control_timeout = 0\n");
        mkdir($this->root.'/engine/users/alice/php/8.2', 0777, true);
        [, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $this->assertSame(PhpErrorLogConfig::FPM_GLOBAL, $this->accountFile('8.3', 'fpm/pool.d/panelalpha-global.conf'));
        $this->assertFileDoesNotExist($this->root.'/engine/users/alice/php/8.2/fpm/pool.d/panelalpha-global.conf');
    }

    public function test_a_version_the_project_does_not_ship_is_left_alone(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $this->assertFileDoesNotExist($this->root . '/engine/users/alice/php/8.2/default.ini');
        $this->assertContains(Privileged::files()->makeDirectories($this->root . '/engine/users/alice/log/php'), $system->commands);
    }

    public function test_the_error_log_file_is_ensured_as_the_account(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        [$system, $project] = $this->hostingProject();

        (new PhpErrorLogConfig())->apply($project);

        $command = $this->accountCommand($system);
        $this->assertSame(Privileged::account()->ensureLogFile(1001, 1001, $this->logFile(), '1001:1001'), $command);
        $this->assertTrue(self::asAccount($command));
        $this->assertSame(['sh', '-c'], array_slice(LocalRoot::plain($command), 0, 2));
        $this->assertSame(['sh', $this->logFile(), '1001:1001'], array_slice(LocalRoot::plain($command), -3));
    }

    public function test_root_never_names_the_error_log_file(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        symlink('/etc/passwd', $this->logFile());

        [$system, $project] = $this->hostingProject();
        (new PhpErrorLogConfig())->apply($project);

        foreach ($system->commands as $command) {
            if (self::asAccount($command)) {
                continue;
            }
            $this->assertNotContains($this->logFile(), $command, implode(' ', $command));
        }
    }

    public function test_the_error_log_file_is_created_appendable(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        [$system, $project] = $this->hostingProject(true);

        (new PhpErrorLogConfig())->apply($project);

        $this->assertTrue(is_file($this->logFile()) && !is_link($this->logFile()));
        $this->assertSame(0664, fileperms($this->logFile()) & 0777);
    }

    public function test_a_symlinked_error_log_is_removed_and_recreated(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        symlink($this->root . '/engine/users/alice/log/missing.txt', $this->logFile());

        [$system, $project] = $this->hostingProject(true);
        (new PhpErrorLogConfig())->apply($project);

        $this->assertFalse(is_link($this->logFile()));
        $this->assertTrue(is_file($this->logFile()));
        $this->assertFileDoesNotExist($this->root . '/engine/users/alice/log/missing.txt');
    }

    public function test_a_symlink_to_an_existing_file_is_removed_and_its_target_left_alone(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        $secret = $this->root . '/engine/users/alice/log/secret.txt';
        file_put_contents($secret, "root secret\n");
        chmod($secret, 0600);
        symlink($secret, $this->logFile());

        [$system, $project] = $this->hostingProject(true);
        (new PhpErrorLogConfig())->apply($project);

        $this->assertFalse(is_link($this->logFile()));
        $this->assertSame('', file_get_contents($this->logFile()));
        $this->assertSame("root secret\n", file_get_contents($secret));
        $this->assertSame(0600, fileperms($secret) & 0777);
    }

    public function test_an_existing_account_owned_log_file_is_kept_in_place(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        file_put_contents($this->logFile(), "kept\n");
        $inode = fileinode($this->logFile());

        [$system, $project] = $this->hostingProject(true, $this->accountOwnerOf($this->logFile()));
        (new PhpErrorLogConfig())->apply($project);

        $this->assertSame("kept\n", file_get_contents($this->logFile()));
        $this->assertSame($inode, fileinode($this->logFile()));
        $this->assertSame(0664, fileperms($this->logFile()) & 0777);
    }

    public function test_a_log_file_someone_else_owns_is_replaced_by_an_account_owned_copy(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        file_put_contents($this->logFile(), "written by the master\n");
        chmod($this->logFile(), 0644);
        $inode = fileinode($this->logFile());

        [$system, $project] = $this->hostingProject(true);
        (new PhpErrorLogConfig())->apply($project);

        $this->assertSame("written by the master\n", file_get_contents($this->logFile()));
        $this->assertNotSame($inode, fileinode($this->logFile()));
        $this->assertSame(0664, fileperms($this->logFile()) & 0777);
        $this->assertSame([PhpErrorLog::FILE_NAME], array_values(array_diff(scandir(dirname($this->logFile())), ['.', '..'])));
    }

    /** A file the account cannot read is reported and kept, never replaced by an empty copy. */
    public function test_a_log_file_the_account_cannot_read_is_left_alone(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php', 0777, true);
        file_put_contents($this->logFile(), "written by the master\n");
        $inode = fileinode($this->logFile());
        $path = (string) getenv('PATH');
        $this->setPath($this->unreadingCat() . ':' . $path);

        [$system, $project] = $this->hostingProject(true);
        try {
            (new PhpErrorLogConfig())->apply($project);
            $this->fail('an unreadable log file must be reported');
        } catch (ProcessFailedException $e) {
            $this->assertStringContainsString('cannot read', $e->getMessage());
        } finally {
            $this->setPath($path);
        }

        $this->assertSame("written by the master\n", file_get_contents($this->logFile()));
        $this->assertSame($inode, fileinode($this->logFile()));
        $this->assertSame([PhpErrorLog::FILE_NAME], array_values(array_diff(scandir(dirname($this->logFile())), ['.', '..'])));
    }

    public function test_a_directory_named_like_the_log_is_left_alone(): void
    {
        $this->account('8.3', "max_execution_time = 600\n", "[www]\n");
        mkdir($this->root . '/engine/users/alice/log/php/php_error.log', 0750, true);

        [$system, $project] = $this->hostingProject(true);
        (new PhpErrorLogConfig())->apply($project);

        $this->assertTrue(is_dir($this->logFile()));
        $this->assertSame(0750, fileperms($this->logFile()) & 0777);
    }

    /**
     * @param list<string> $command
     */
    public static function asAccount(array $command): bool
    {
        $ids = array_slice(LocalRoot::values($command), 0, 2);

        return str_starts_with((string) LocalRoot::action($command), 'account.')
            && count($ids) === 2 && ctype_digit($ids[0]) && ctype_digit($ids[1]);
    }

    /**
     * @param object{commands: list<list<string>>} $system
     * @return list<string>
     */
    private function accountCommand(object $system): array
    {
        $found = array_values(array_filter($system->commands, fn (array $c): bool => in_array($this->logFile(), $c, true)));
        $this->assertCount(1, $found);

        return $found[0];
    }

    /** A `cat` that fails as an account without read permission does; the suite runs as root, which reads anything. */
    private function unreadingCat(): string
    {
        $dir = $this->root . '/bin';
        mkdir($dir);
        file_put_contents($dir . '/cat', "#!/bin/sh\necho 'cat: Permission denied' >&2\nexit 1\n");
        chmod($dir . '/cat', 0755);

        return $dir;
    }

    /** A child process takes PATH from $_ENV when PHP fills it, and from the environment otherwise. */
    private function setPath(string $path): void
    {
        putenv('PATH=' . $path);
        $_ENV['PATH'] = $path;
    }

    /** An account is never uid 0, so a run as root hands the file to a stand-in account first. */
    private function accountOwnerOf(string $file): string
    {
        if (posix_geteuid() !== 0) {
            return fileowner($this->root) . ':' . filegroup($this->root);
        }

        chown($file, 1001);
        chgrp($file, 1001);

        return '1001:1001';
    }

    private function logFile(): string
    {
        return $this->root . '/engine/users/alice/log/php/php_error.log';
    }

    private function account(string $version, string $ini, string $pool): void
    {
        $dir = $this->root . "/engine/users/alice/php/{$version}";
        mkdir($dir . '/fpm/pool.d', 0777, true);
        file_put_contents($dir . '/default.ini', $ini);
        file_put_contents($dir . '/fpm/pool.d/www.conf', $pool);
    }

    private function accountFile(string $version, string $relative): string
    {
        return (string) file_get_contents($this->root . "/engine/users/alice/php/{$version}/{$relative}");
    }

    /**
     * @return array{0: System, 1: PhpHosting}
     */
    private function hostingProject(bool $runAsAccount = false, string $owner = '1001:1001'): array
    {
        $system = new class ($this->root, $runAsAccount) extends System {
            /** @var list<list<string>> */
            public array $commands = [];

            public function __construct(private string $root, private bool $runAsAccount)
            {
            }

            public function engineDirPath(): string
            {
                return $this->root . '/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->commands[] = (array) $cmd;
                if ($this->runAsAccount && PhpErrorLogConfigTest::asAccount((array) $cmd)) {
                    return (new Process(LocalRoot::plain((array) $cmd)))->mustRun()->getOutput();
                }

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                return new Process(['true']);
            }
        };

        $model = new ModelsUser();
        $model->username = 'alice';
        [$uid, $gid] = array_map('intval', explode(':', $owner));
        $model->setDetails(['template' => 'default', 'UID' => $uid, 'GID' => $gid]);

        $project = (new ProjectAggregate($system, $model))->runtime();
        $this->assertInstanceOf(PhpHosting::class, $project);

        return [$system, $project];
    }
}
