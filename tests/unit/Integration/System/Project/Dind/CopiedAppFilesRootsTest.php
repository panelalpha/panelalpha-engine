<?php

namespace Tests\Integration\System\Project\Dind;

use App\Models\User;
use App\System;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\CopiedAppFiles;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A recipe keeps what a redeploy must not wipe in ~/.panelalpha, a configuration file holding the database login among
 * it: a copy's is searched like its checkout.
 */
class CopiedAppFilesRootsTest extends TestCase
{
    use InMemoryDatabase;

    /** @var list<string> the command line of each rewrite the account ran */
    public array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32)), 'env.USERS_DB_HOST' => 'localhost']);
        $this->app->forgetInstance('encrypter');
    }

    public function test_the_checkout_and_the_account_config_are_both_searched_for_the_sources_login(): void
    {
        [$live, $stg] = $this->pair();

        $rewritten = $this->files($stg)->repointFrom(new Dind\CopiedFromProject($live));

        $this->assertCount(2, $this->ran);
        $this->assertStringContainsString('/home/stg/project', $this->ran[0]);
        $this->assertStringContainsString('/home/stg/.panelalpha', $this->ran[1]);
        $this->assertStringContainsString('live-secret', $this->ran[1]);
        $this->assertSame(['config/app.ini', '~/.panelalpha/app/settings.env'], $rewritten);
    }

    public function test_a_renamed_database_login_is_searched_for_in_both(): void
    {
        [, $stg] = $this->pair();

        $rewritten = $this->files($stg)->renameDatabaseLogins(['live_extra' => 'stg_extra']);

        $this->assertCount(2, $this->ran);
        $this->assertStringContainsString('/home/stg/.panelalpha', $this->ran[1]);
        $this->assertSame(['config/app.ini', '~/.panelalpha/app/settings.env'], $rewritten);
    }

    /** @return array{0: User, 1: User} */
    private function pair(): array
    {
        $live = $this->makeUser('live', ['template' => 'dind', 'mysql_prefix' => 'live_', 'UID' => 1001, 'GID' => 1001], 'live.example.test');
        $stg = $this->makeUser('stg', ['template' => 'dind', 'mysql_prefix' => 'stg_', 'UID' => 1002, 'GID' => 1002], 'stg.example.test');
        $live->setDetails([AppDatabase::PASSWORD_DETAIL => 'live-secret']);
        $live->save();
        $stg->setDetails([AppDatabase::PASSWORD_DETAIL => 'stg-secret']);
        $stg->save();

        return [$live->refresh(), $stg->refresh()];
    }

    private function files(User $user): CopiedAppFiles
    {
        $system = new class($this) extends System
        {
            public function __construct(private readonly CopiedAppFilesRootsTest $test) {}

            public function homesDirPath(): string
            {
                return '/home';
            }

            public function exec(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $this->test->ran[] = implode(' ', (array) $cmd);

                return count($this->test->ran) === 1 ? "config/app.ini\n" : "app/settings.env\n";
            }
        };
        $runtime = (new ProjectAggregate($system, $user))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return new CopiedAppFiles($runtime);
    }
}
