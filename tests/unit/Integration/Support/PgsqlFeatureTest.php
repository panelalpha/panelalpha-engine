<?php

namespace Tests\Integration\Support;

use App\Models\Setting;
use App\Support\PgsqlFeature;
use App\System;
use App\System\Privileged;
use Symfony\Component\Process\Process;
use Tests\Support\FakeProcess;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * PostgreSQL is on exactly when its settings row says so: turning it on puts
 * `pgsql` in compose's COMPOSE_PROFILES and starts sites-pgsql through the
 * root broker before the row is written, turning it off removes all three,
 * and is refused while a project still uses it.
 */
class PgsqlFeatureTest extends TestCase
{
    use InMemoryDatabase;

    private string $dir;

    /** @var list<list<string>> */
    private array $commands = [];

    /** @var list<list<string>> */
    private array $asked = [];

    private bool $answering = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->dir = sys_get_temp_dir().'/pgsql-feature-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    public function test_it_is_off_by_default_and_a_profile_written_by_hand_does_not_turn_it_on(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full,pgsql\n");
        $this->assertFalse($this->feature()->enabled());

        Setting::set(PgsqlFeature::SETTING, '1');
        $this->assertTrue($this->feature()->enabled());
    }

    public function test_turning_it_on_writes_a_password_and_the_profile_then_starts_the_server(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full\nUSERS_PGSQL_ROOT_PASSWORD=\n");

        $this->feature()->enable();

        $env = (string) file_get_contents($this->dir.'/.env');
        $this->assertStringContainsString("COMPOSE_PROFILES=full,pgsql\n", $env);
        $this->assertMatchesRegularExpression('/^USERS_PGSQL_ROOT_PASSWORD=[A-Za-z0-9]{24}$/m', $env);
        $this->assertSame([Privileged::engineCompose($this->dir)->upWithoutDependencies('sites-pgsql')], $this->commands);
        $this->assertTrue($this->feature()->enabled());
    }

    public function test_the_profile_is_written_once(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full,pgsql\nUSERS_PGSQL_ROOT_PASSWORD=keep-me\n");

        $this->feature()->enable();

        $this->assertStringContainsString("COMPOSE_PROFILES=full,pgsql\n", (string) file_get_contents($this->dir.'/.env'));
    }

    public function test_a_server_that_never_answers_leaves_it_off(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full\nUSERS_PGSQL_ROOT_PASSWORD=keep-me\n");
        $this->answering = false;
        $feature = $this->feature();

        try {
            $feature->enable(readySeconds: 0);
            $this->fail('enable should have given up');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('did not accept connections', $e->getMessage());
        }

        $this->assertFalse($feature->enabled());
    }

    public function test_an_existing_password_is_kept(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full\nUSERS_PGSQL_ROOT_PASSWORD=keep-me\n");

        $this->feature()->enable();

        $this->assertSame('keep-me', $this->feature()->password());
    }

    public function test_turning_it_off_removes_the_server_and_the_profile(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full,pgsql\n");
        Setting::set(PgsqlFeature::SETTING, '1');

        $this->feature()->disable();

        $this->assertStringContainsString("COMPOSE_PROFILES=full\n", (string) file_get_contents($this->dir.'/.env'));
        $this->assertSame([Privileged::engineCompose($this->dir)->sitesPgsqlRemove()], $this->commands);
        $this->assertFalse($this->feature()->enabled());
    }

    public function test_readiness_is_asked_of_the_broker(): void
    {
        $this->feature()->running();

        $this->assertSame([Privileged::engineCompose($this->dir)->sitesPgsqlReady()], $this->asked);
    }

    public function test_turning_it_off_is_refused_while_a_project_uses_it(): void
    {
        $this->writeEnv("COMPOSE_PROFILES=full,pgsql\n");
        Setting::set(PgsqlFeature::SETTING, '1');
        $shop = $this->makeUser('shop', ['mysql_prefix' => 'shop_']);
        $shop->pgsqlDatabases()->create(['database' => 'shop_app']);
        $shop->pgsqlUsers()->create(['user' => 'shop_web']);

        try {
            $this->feature()->disable();
            $this->fail('disable should have been refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('shop (1 database(s), 1 user(s))', $e->getMessage());
        }

        $this->assertSame([], $this->commands);
        $this->assertTrue($this->feature()->enabled());
    }

    public function test_already_on_is_switched_on_and_answering_and_already_off_is_neither(): void
    {
        Setting::set(PgsqlFeature::SETTING, '1');
        $this->assertTrue($this->feature()->alreadyOn());
        $this->assertFalse($this->feature()->alreadyOff());

        $this->answering = false;
        $this->assertFalse($this->feature()->alreadyOn());
        $this->assertFalse($this->feature()->alreadyOff());

        Setting::forget(PgsqlFeature::SETTING);
        $this->assertTrue($this->feature()->alreadyOff());

        $this->answering = true;
        $this->assertFalse($this->feature()->alreadyOff());
    }

    private function writeEnv(string $contents): void
    {
        file_put_contents($this->dir.'/.env', $contents);
    }

    private function feature(): PgsqlFeature
    {
        $commands = &$this->commands;
        $asked = &$this->asked;
        $answering = &$this->answering;

        return new PgsqlFeature(new class($this->dir, $commands, $asked, $answering) extends System
        {
            /**
             * @param  list<list<string>>  $commands
             * @param  list<list<string>>  $asked
             */
            public function __construct(private string $dir, private array &$commands, private array &$asked, private bool &$answering) {}

            public function engineDirPath(): string
            {
                return $this->dir;
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->commands[] = (array) $cmd;

                return '';
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $this->asked[] = (array) $cmd;

                return $this->answering ? FakeProcess::ok('') : FakeProcess::failed();
            }
        });
    }
}
