<?php

namespace Tests\Integration\Files;

use PDO;
use PHPUnit\Framework\SkippedTest;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * A file test that skips in setUp() still has its tearDown() run, on whatever database
 * the run was configured with, which inside an engine's core container is the engine's own.
 */
class SkippedFileTestsKeepTheConfiguredDatabaseTest extends TestCase
{
    private const array ENV_KEYS = ['DB_CONNECTION', 'DB_DATABASE', 'PATH'];

    private string $database;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        foreach (self::ENV_KEYS as $key) {
            $this->savedEnv[$key] = getenv($key);
        }
        $this->database = sys_get_temp_dir().'/pa-configured-db-'.bin2hex(random_bytes(4)).'.sqlite';
        $pdo = new PDO('sqlite:'.$this->database);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
        $pdo->exec("INSERT INTO users (username) VALUES ('live')");
        $this->setEnv('DB_CONNECTION', 'sqlite');
        $this->setEnv('DB_DATABASE', $this->database);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            $value === false ? $this->unsetEnv($key) : $this->setEnv($key, $value);
        }
        @unlink($this->database);
    }

    public function test_mkdir_skipped_as_root_leaves_the_configured_users_table(): void
    {
        $this->setUpAndTearDown(new FileMkdirHttpTest('test_a_folder_inside_one_the_account_can_write_is_made'));

        $this->assertSame(['live'], $this->configuredUsernames());
    }

    public function test_unzip_skipped_without_tar_leaves_the_configured_users_table(): void
    {
        $noTools = sys_get_temp_dir().'/pa-no-tar-'.bin2hex(random_bytes(4));
        mkdir($noTools);
        $path = (string) getenv('PATH');
        $this->setEnv('PATH', $noTools);

        try {
            $this->setUpAndTearDown(
                new FileUnzipHttpTest('test_an_archive_is_unpacked_into_the_destination'),
                fn () => $this->setEnv('PATH', $path),
            );
        } finally {
            rmdir($noTools);
        }

        $this->assertSame(['live'], $this->configuredUsernames());
    }

    private function setUpAndTearDown(TestCase $test, ?\Closure $beforeTearDown = null): void
    {
        try {
            (new ReflectionMethod($test, 'setUp'))->invoke($test);
        } catch (SkippedTest) {
        } finally {
            $beforeTearDown?->__invoke();
            (new ReflectionMethod($test, 'tearDown'))->invoke($test);
        }
    }

    /** @return list<string> */
    private function configuredUsernames(): array
    {
        $pdo = new PDO('sqlite:'.$this->database);
        $exists = $pdo->query("SELECT count(*) FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
        if ((int) $exists === 0) {
            return [];
        }

        return $pdo->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN);
    }

    private function setEnv(string $key, string $value): void
    {
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    private function unsetEnv(string $key): void
    {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}
