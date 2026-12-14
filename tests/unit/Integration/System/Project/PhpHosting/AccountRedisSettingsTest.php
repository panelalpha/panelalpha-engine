<?php

namespace Tests\Integration\System\Project\PhpHosting;

use App\Lib\Project\RuntimeSettings;
use App\Models\User as ModelsUser;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\EnvironmentSetup;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\LocalRoot;
use Tests\TestCase;

/**
 * The PHP hosting account's Redis runs with the settings the project stores: the engine's defaults (128mb,
 * allkeys-lru, no snapshots) unless the project sets its own, and never a value that would stop Redis from starting.
 */
class AccountRedisSettingsTest extends TestCase
{
    private const TEMPLATES = ['docker-compose.yml', 'docker-compose.yml-fpm', 'docker-compose.yml-fpm-apache', 'docker-compose.yml-ls'];

    private string $projectDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->projectDir = sys_get_temp_dir().'/pa-redis-settings-'.bin2hex(random_bytes(4));
        mkdir($this->projectDir.'/redis/conf.d', 0777, true);
        mkdir($this->projectDir.'/services', 0777, true);
    }

    protected function tearDown(): void
    {
        @unlink($this->projectDir.'/redis/conf.d/custom.conf');
        @rmdir($this->projectDir.'/redis/conf.d');
        @rmdir($this->projectDir.'/redis');
        @rmdir($this->projectDir.'/services');
        @rmdir($this->projectDir);
        Mockery::close();
        parent::tearDown();
    }

    public function test_every_php_hosting_template_mounts_the_settings_where_redis_reads_them(): void
    {
        foreach (self::TEMPLATES as $name) {
            $template = (string) file_get_contents(self::templateDir()."/{$name}.blade.php");

            $this->assertMatchesRegularExpression('#^      - \./redis/conf\.d/:/etc/redis/conf\.d/:ro$#m', $template, $name);
        }
    }

    public function test_redis_starts_with_the_settings_file_after_its_own_config(): void
    {
        $run = (string) file_get_contents(self::templateDir().'/services/redis/run');

        $this->assertStringContainsString('--include /etc/redis/conf.d/custom.conf', $run);
        $this->assertMatchesRegularExpression('#s6-setuidgid redis test -r /etc/redis/conf\.d/custom\.conf#', $run, 'a file Redis cannot read is left out, not a failed start');
        $this->assertStringContainsString('exec s6-setuidgid redis redis-server "$@"', $run);
    }

    /** @return array<string, array{string, string}> */
    public static function refusedByRedis(): array
    {
        return [
            'maxmemory not a size' => ['maxmemory abc', 'maxmemory'],
            'maxmemory negative' => ['maxmemory -1', 'maxmemory'],
            'maxmemory with a unit Redis lacks' => ['maxmemory 2tb', 'maxmemory'],
            'save not numbers' => ['save sometimes', 'save'],
            'save without its pair' => ['save 900', 'save'],
            'hz negative' => ['hz -5', 'hz'],
            'timeout negative' => ['timeout -1', 'timeout'],
            'maxmemory-samples zero' => ['maxmemory-samples 0', 'maxmemory-samples'],
            'maxmemory-samples above 64' => ['maxmemory-samples 65', 'maxmemory-samples'],
            'lfu-log-factor negative' => ['lfu-log-factor -2', 'lfu-log-factor'],
        ];
    }

    #[DataProvider('refusedByRedis')]
    public function test_a_value_redis_refuses_keeps_the_default(string $line, string $key): void
    {
        $defaults = RuntimeSettings::redis(null);

        $this->assertSame($defaults[$key], RuntimeSettings::redis($line)[$key]);
    }

    public function test_values_redis_takes_are_kept(): void
    {
        $settings = RuntimeSettings::redis("maxmemory 1GB\nsave 3600 1 300 100\nhz 50\ntimeout 300\nmaxmemory-samples 10\nlfu-decay-time 0");

        $this->assertSame('1GB', $settings['maxmemory']);
        $this->assertSame('3600 1 300 100', $settings['save']);
        $this->assertSame('50', $settings['hz']);
        $this->assertSame('300', $settings['timeout']);
        $this->assertSame('10', $settings['maxmemory-samples']);
        $this->assertSame('0', $settings['lfu-decay-time']);
        $this->assertSame('""', RuntimeSettings::redis(null)['save'], 'no snapshots by default');
    }

    public function test_the_settings_file_is_readable_by_redis_and_a_running_redis_is_restarted_when_it_changes(): void
    {
        file_put_contents($this->projectDir.'/redis/conf.d/custom.conf', "maxmemory 128mb\n");
        $host = $this->host();

        $this->apply($host, ['maxmemory' => '64mb']);

        $this->assertContains('files.changeMode 644 '.$this->projectDir.'/redis/conf.d/custom.conf', $host->root);
        $this->assertContains(
            Privileged::accountContainer('alice')->exec(['s6-svc', '-r', '/run/service/redis']),
            $host->executed,
        );
    }

    public function test_redis_is_left_running_when_its_settings_did_not_change(): void
    {
        file_put_contents($this->projectDir.'/redis/conf.d/custom.conf', "maxmemory 64mb\n");
        $host = $this->host();

        $this->apply($host, ['maxmemory' => '64mb']);

        $this->assertSame([], $host->executed);
    }

    /** @param  array<string, string>  $settings */
    private function apply(RedisSettingsHost $host, array $settings): void
    {
        $model = Mockery::mock(ModelsUser::class)->makePartial();
        $model->username = 'alice';
        $model->shouldReceive('getRedisConfig')->andReturn($settings);

        (new EnvironmentSetup)->applyRedisSettings(new PhpHosting(new ProjectAggregate($host, $model)));
    }

    private function host(): RedisSettingsHost
    {
        return new RedisSettingsHost($this->projectDir);
    }

    private static function templateDir(): string
    {
        return dirname(__DIR__, 6).'/templates/user/default/project';
    }
}

/** Copies the settings into the project dir as root would, and records the rest. */
final class RedisSettingsHost extends System
{
    /** @var list<string> */
    public array $root = [];

    /** @var list<array<int, string>|string> */
    public array $executed = [];

    public function __construct(private readonly string $projectDir) {}

    public function projectDirPath(string $username): string
    {
        return $this->projectDir;
    }

    public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
    {
        $action = is_array($cmd) ? LocalRoot::action($cmd) : null;
        if ($action === 'files.copy') {
            [$source, $target] = LocalRoot::values($cmd);
            file_put_contents($target, (string) file_get_contents($source));
        }
        $this->root[] = trim(($action ?? '').' '.implode(' ', is_array($cmd) && $action !== null ? LocalRoot::values($cmd) : []));

        return FakeProcess::ok();
    }

    public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
    {
        if (is_array($cmd) && LocalRoot::action($cmd) === 'account-container.exec') {
            $this->executed[] = $cmd;

            return '';
        }

        return 'php';
    }
}
