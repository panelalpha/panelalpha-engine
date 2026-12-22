<?php

namespace Tests\Integration\Php;

use App\Http\Middleware\Authenticate;
use App\Lib\Domains\DomainPhpVersion;
use App\Models\Domain;
use App\Models\User;
use App\System;
use App\System\Privileged;
use App\System\Project as ProjectAggregate;
use App\System\Project\CustomIniLock;
use App\System\Project\PhpDirectiveValues;
use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\FpmStack;
use App\System\Project\PhpHosting\Services\RunnerServiceManager;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use Symfony\Component\Process\Process;
use Tests\Support\LocalRoot;
use Tests\TestCase;

class PhpDirectivesHttpTest extends TestCase
{
    private string $tmpRoot;

    private System $system;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/pa-php-directives-' . bin2hex(random_bytes(4));
        mkdir($this->tmpRoot . '/engine/templates/user/default/project/php', 0777, true);
        file_put_contents(
            $this->tmpRoot . '/engine/templates/user/default/project/php/versions-available',
            "8.3\n8.2\n"
        );
        putenv('PA_ROOT_LOCAL_ROOTS=' . json_encode(['engine' => $this->tmpRoot . '/engine', 'homes' => $this->tmpRoot . '/home']));

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        $users = require base_path('database/migrations/2014_10_12_000000_create_users_table.php');
        $domains = require base_path('database/migrations/2022_09_06_160855_create_domains_table.php');
        $users->up();
        $domains->up();

        $this->system = $this->fakeSystem($this->tmpRoot);
        $this->app->instance(System::class, $this->system);
        $this->withoutMiddleware(Authenticate::class);
        $this->setCurrentWebserver('nginx');
    }

    protected function tearDown(): void
    {
        $this->setCurrentWebserver(null);
        putenv('PA_ROOT_LOCAL_ROOTS');
        Schema::dropIfExists('domains');
        Schema::dropIfExists('users');
        $this->removeTree($this->tmpRoot);
        parent::tearDown();
    }

    public function test_missing_domain_directive_file_reads_as_an_empty_object(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');

        $response = $this->getJson('/api/domains/a.example/php-directives');

        $response->assertOk();
        $this->assertSame('{"data":{}}', $response->getContent());
    }

    public function test_put_replaces_the_document_root_file_and_get_returns_it(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M', 'upload_max_filesize' => '64M'],
        ]);

        $response->assertNoContent();
        $path = $this->userIni('a.example');
        $this->assertSame(
            "memory_limit=256M\nupload_max_filesize=64M\n",
            file_get_contents($path)
        );
        $writes = array_values(array_filter($this->journal(), static fn (array $argv): bool => in_array($path, $argv, true)));
        $this->assertCount(1, $writes, 'one command writes the file, and no chown or chmod follows it');
        $this->assertSame(['bash', '-c', 'exec "${@:2}" < "$1"', 'bash'], array_slice($writes[0], 0, 4));
        $this->assertSame(Privileged::accountFiles(1001, 1001)->write($path, '644'), array_slice($writes[0], 5));

        $read = $this->getJson('/api/domains/a.example/php-directives');
        $read->assertOk();
        $read->assertExactJson([
            'data' => ['memory_limit' => '256M', 'upload_max_filesize' => '64M'],
        ]);
    }

    public function test_empty_settings_delete_the_file(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        file_put_contents($this->userIni('a.example'), "memory_limit=256M\n");

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => [],
        ]);

        $response->assertNoContent();
        $this->assertFileDoesNotExist($this->userIni('a.example'));
        $again = $this->getJson('/api/domains/a.example/php-directives');
        $this->assertSame('{"data":{}}', $again->getContent());
    }

    /** The 422 for an unreadable auto_prepend_file tells the user to leave the value empty; that has to clear it. */
    public function test_an_empty_or_null_value_clears_that_directive_and_keeps_the_others(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        file_put_contents(
            $this->userIni('a.example'),
            "memory_limit=256M\nauto_prepend_file=/var/www/a.example/public_html/x.php\nauto_append_file=/var/www/a.example/public_html/y.php\n"
        );

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M', 'auto_prepend_file' => '', 'auto_append_file' => null],
        ])->assertNoContent();

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->userIni('a.example')));
        $this->getJson('/api/domains/a.example/php-directives')
            ->assertExactJson(['data' => ['memory_limit' => '256M']]);

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => ''],
        ])->assertNoContent();
        $this->assertFileDoesNotExist($this->userIni('a.example'));
    }

    public function test_invalid_ini_does_not_replace_the_file(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=256M\n");

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => "256M; dropped"],
        ]);

        $response->assertStatus(422);
        $this->assertSame("memory_limit=256M\n", file_get_contents($path));
    }

    public function test_unreadable_ini_is_rejected_and_left_in_place(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=\"unclosed\n");

        $response = $this->getJson('/api/domains/a.example/php-directives');

        $response->assertStatus(422);
        $this->assertSame("memory_limit=\"unclosed\n", file_get_contents($path));
    }

    public function test_missing_document_root_is_rejected_without_creating_it(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
        ]);

        $response->assertStatus(422);
        $this->assertDirectoryDoesNotExist(dirname($this->userIni('a.example')));
    }

    public function test_a_folder_named_user_ini_is_a_422_naming_it_and_is_left_in_place(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        mkdir($path);
        file_put_contents($path.'/keep.txt', 'mine');

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('folder named .user.ini', (string) $response->json('errors.settings.0'));
        $this->assertSame('mine', file_get_contents($path.'/keep.txt'));
    }

    public function test_unknown_domain_and_alias_are_not_found(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html', ['www.a.example']);

        $this->getJson('/api/domains/missing.example/php-directives')->assertNotFound();
        $this->getJson('/api/domains/www.a.example/php-directives')->assertNotFound();
        $this->putJson('/api/domains/www.a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
        ])->assertNotFound();
    }

    public function test_domains_that_share_a_document_root_share_directives(): void
    {
        $this->account();
        $this->domain('a.example', '/shared/public_html');
        $this->domain('b.example', '/shared/public_html');
        mkdir($this->home() . '/shared/public_html', 0777, true);

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '128M'],
        ])->assertNoContent();

        $this->getJson('/api/domains/b.example/php-directives')
            ->assertOk()
            ->assertExactJson(['data' => ['memory_limit' => '128M']]);
    }

    /** A save runs the cache check and nothing else: no restart, no signal outside the check. */
    public function test_put_runs_the_cache_check_and_restarts_no_handler(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.2');
        $this->makeDocumentRoot('a.example');

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
        ])->assertNoContent();

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->userIni('a.example')));
        $this->assertSame(1, $this->scriptCount(FpmStack::reloadScript('8.2')));
        $this->assertCount(2, $this->journal(), 'the file write and the cache check');
        $this->assertSame(0, $this->restartCount('8.2'));
    }

    public function test_clearing_domain_directives_runs_the_cache_check_and_restarts_no_handler(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.2');
        $this->makeDocumentRoot('a.example');
        file_put_contents($this->userIni('a.example'), "memory_limit=256M\n");

        $this->putJson('/api/domains/a.example/php-directives', ['settings' => []])->assertNoContent();

        $this->assertFileDoesNotExist($this->userIni('a.example'));
        $this->assertSame(1, $this->scriptCount(FpmStack::reloadScript('8.2')));
        $this->assertCount(2, $this->journal(), 'the file removal and the cache check');
        $this->assertSame(0, $this->restartCount('8.2'));
    }

    public function test_a_refused_domain_map_signals_nothing(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.2');
        $this->makeDocumentRoot('a.example');

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M; no'],
        ])->assertStatus(422);

        $this->assertSame(0, $this->handlerSignals());
    }

    public function test_comments_and_sections_are_omitted_and_a_later_write_drops_them(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        $original = "memory_limit=256M\n; keep me\n[section]\nbar=1\n";
        file_put_contents($path, $original);

        $read = $this->getJson('/api/domains/a.example/php-directives');
        $read->assertOk();
        $read->assertExactJson(['data' => ['memory_limit' => '256M']]);
        $this->assertSame($original, file_get_contents($path));

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
        ])->assertNoContent();
        $this->assertSame("memory_limit=256M\n", file_get_contents($path));
    }

    public function test_a_document_root_that_escapes_the_home_is_rejected(): void
    {
        $this->account();
        $this->domain('a.example', '/../../outside');

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
        ]);

        $response->assertStatus(422);
        $this->assertFileDoesNotExist($this->tmpRoot . '/outside/.user.ini');
    }

    public function test_account_directive_write_changes_only_the_named_version(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "display_errors=0\n");
        $this->writeAccountIni('8.3', "display_errors=1\n");

        $response = $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '256M'],
        ]);

        $response->assertNoContent();
        $this->assertSame("display_errors=0\nmemory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame("display_errors=1\n", file_get_contents($this->accountIni('8.3')));
        $this->assertSame(1, $this->reloadCount('8.2'), 'php-fpm reloads in place');
        $this->assertSame(0, $this->restartCount('8.2'), 'and is not restarted');
        $this->assertSame(0, $this->handlerCount('8.3'));
    }

    /**
     * A file left written after a failed restart would come into force at the next restart (a webserver switch
     * rebuilding the account), although the save was refused.
     */
    public function test_an_account_directive_save_whose_restart_fails_puts_the_previous_file_back(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "display_errors=0\n");
        $this->system->failing = FpmStack::reloadConfigScript('8.2');

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '256M'],
        ])->assertStatus(422);

        $this->assertSame("display_errors=0\n", file_get_contents($this->accountIni('8.2')));
    }

    /** The refusal named the file where the engine keeps the project on the host, which is not the client's to know. */
    public function test_an_account_ini_that_cannot_be_written_is_a_422_without_the_engines_host_path(): void
    {
        $this->account();
        mkdir($this->accountIni('8.2'), 0777, true);

        $response = $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '256M'],
        ])->assertStatus(422)->assertJsonValidationErrors('settings');

        $message = (string) ($response->json('errors')['settings'][0] ?? '');
        $this->assertStringStartsWith('Could not set php.ini directives.', $message);
        $this->assertStringContainsString('php/8.2/custom.ini', $message);
        $this->assertStringNotContainsString($this->tmpRoot, $message);
        $this->assertStringNotContainsString('/engine/', $message);
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    public function test_an_account_directive_save_while_the_php_webserver_is_switched_is_a_409_and_writes_nothing(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "display_errors=0\n");
        $this->system->switching = true;

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '256M'],
        ])->assertStatus(409)->assertJsonPath('problems.0.code', 'webserver_switching');

        $this->assertSame("display_errors=0\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    public function test_empty_account_directives_clear_only_that_version_and_reload_it(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");
        $this->writeAccountIni('8.3', "memory_limit=128M\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => [],
            'replace' => true,
        ])->assertNoContent();

        $this->assertSame('', file_get_contents($this->accountIni('8.2')));
        $this->assertSame("memory_limit=128M\n", file_get_contents($this->accountIni('8.3')));
        $this->assertSame(1, $this->reloadCount('8.2'), 'php-fpm reloads in place');
        $this->assertSame(0, $this->restartCount('8.2'), 'and is not restarted');
        $this->assertSame(0, $this->handlerCount('8.3'));
    }

    /** One directive does not replace the whole set, and `{}` clears nothing. */
    public function test_account_directives_change_only_the_ones_named_and_null_removes_one(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\nmax_execution_time=60\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', ['php_version' => '8.2', 'settings' => []])
            ->assertNoContent();
        $this->assertSame("memory_limit=256M\nmax_execution_time=60\n", file_get_contents($this->accountIni('8.2')));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '512M', 'max_execution_time' => null, 'max_input_vars' => '3000'],
        ])->assertNoContent();
        $this->assertSame("memory_limit=512M\nmax_input_vars=3000\n", file_get_contents($this->accountIni('8.2')));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['upload_max_filesize' => '64M'],
            'replace' => true,
        ])->assertNoContent();
        $this->assertSame("upload_max_filesize=64M\n", file_get_contents($this->accountIni('8.2')));
    }

    /**
     * A change reads the set and writes it back, so each change waits for the one before it, and one that cannot get
     * its turn is refused instead of overwriting it.
     */
    public function test_an_account_ini_change_while_another_is_being_written_is_refused_and_writes_nothing(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");
        config(['php.custom_ini_lock_wait_seconds' => 0]);
        $held = Cache::lock(CustomIniLock::key('alice'), 60);
        $this->assertTrue($held->get());

        try {
            $response = $this->putJson('/api/projects/alice/php/custom-ini-settings', [
                'php_version' => '8.2',
                'settings' => ['max_input_vars' => '4321'],
            ]);
        } finally {
            $held->forceRelease();
        }

        $response->assertStatus(409)->assertJsonPath('problems.0.code', 'php_ini_busy');
        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    /** The lock is the project's, in any letter case, and a change gives it back when it is done. */
    public function test_an_account_ini_change_releases_the_projects_lock(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', '');
        $key = CustomIniLock::key('alice');
        $this->assertSame($key, CustomIniLock::key('ALICE'));
        $this->assertNotSame($key, CustomIniLock::key('bob'));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', ['php_version' => '8.2', 'settings' => ['memory_limit' => '256M']])
            ->assertNoContent();

        $lock = Cache::lock($key, 60);
        $this->assertTrue($lock->get(), 'the lock was not released');
        $lock->forceRelease();
    }

    public function test_an_account_directive_name_php_does_not_know_is_a_422_unknown_field_and_writes_nothing(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['zz_bad_directive' => '1', 'max_execution_time' => '120'],
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'settings.zz_bad_directive')
            ->assertJsonPath('problems.0.code', 'unknown_field')
            ->assertJsonCount(1, 'problems');

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '128M'],
            'replce' => true,
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'replce')
            ->assertJsonPath('problems.0.code', 'unknown_field');

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    /**
     * The names are checked against the PHP version written to, not the engine's own: fiber.stack_size
     * came with PHP 8.1, and PHP 8.0 ignores it.
     */
    public function test_an_account_directive_name_is_checked_against_that_php_version(): void
    {
        file_put_contents($this->tmpRoot . '/engine/templates/user/default/project/php/versions-available', "8.3\n8.2\n8.0\n");
        $this->account();
        $this->writeAccountIni('8.0', '');
        $this->writeAccountIni('8.2', '');

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.0',
            'settings' => ['fiber.stack_size' => '1M'],
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'settings.fiber.stack_size')
            ->assertJsonPath('problems.0.code', 'unknown_field');
        $this->assertSame('', file_get_contents($this->accountIni('8.0')));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['fiber.stack_size' => '1M'],
        ])->assertNoContent();
        $this->assertSame("fiber.stack_size=1M\n", file_get_contents($this->accountIni('8.2')));
    }

    /** The refusal's example is the domain's document root as the project's PHP sees it, not the home's public_html. */
    public function test_a_refused_included_file_names_the_domains_document_root(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $this->writeAccountIni('8.2', '');
        $example = '/var/www/a.example/public_html/prepend.php';

        $domain = $this->putJson('/api/domains/a.example/php-directives', ['settings' => ['auto_prepend_file' => 'prepend.php']]);
        $domain->assertStatus(422);
        $this->assertStringContainsString("({$example})", $domain->json('errors')['settings.auto_prepend_file'][0]);
        $project = $this->putJson('/api/projects/alice/php/custom-ini-settings', ['php_version' => '8.2', 'settings' => ['auto_append_file' => 'append.php']]);
        $project->assertStatus(422);
        $this->assertStringContainsString("({$example})", $project->json('errors')['settings.auto_append_file'][0], 'the main domain\'s');
    }

    /** A prepended file that is not there stops every request with a fatal error. */
    public function test_a_prepended_or_appended_file_must_be_inside_the_project(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', '');

        foreach (['/nonexistent/x.php', '/var/www/../../etc/passwd', '/var/www/', 'prepend.php'] as $path) {
            $this->putJson('/api/projects/alice/php/custom-ini-settings', [
                'php_version' => '8.2',
                'settings' => ['auto_prepend_file' => $path],
            ])->assertStatus(422)->assertJsonValidationErrors(['settings.auto_prepend_file']);
        }
        $this->assertSame('', file_get_contents($this->accountIni('8.2')));

        $this->accountScript('public_html/prepend.php');
        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['auto_prepend_file' => '/var/www/public_html/prepend.php', 'auto_append_file' => 'none'],
        ])->assertNoContent();
        $this->assertSame("auto_prepend_file=/var/www/public_html/prepend.php\nauto_append_file=none\n", file_get_contents($this->accountIni('8.2')));
    }

    /** Being inside the project is not enough: a file that is not there takes the whole site down. */
    public function test_a_prepended_or_appended_file_that_is_not_there_is_refused_by_name(): void
    {
        $this->account();
        $this->pinHome();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        foreach (['auto_prepend_file', 'auto_append_file'] as $directive) {
            $response = $this->putJson('/api/projects/alice/php/custom-ini-settings', [
                'php_version' => '8.2',
                'settings' => [$directive => '/var/www/public_html/prepend.php'],
            ])->assertStatus(422);
            $this->assertSame(
                [PhpDirectiveValues::missingScript($directive, '/var/www/public_html/prepend.php')],
                $response->json('errors')["settings.{$directive}"] ?? null
            );
        }
        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    public function test_a_domain_s_prepended_file_must_be_there_too(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $this->pinHome();

        $response = $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M', 'auto_prepend_file' => '/var/www/a.example/public_html/prepend.php'],
        ])->assertStatus(422);
        $this->assertSame(
            [PhpDirectiveValues::missingScript('auto_prepend_file', '/var/www/a.example/public_html/prepend.php')],
            $response->json('errors')['settings.auto_prepend_file'] ?? null
        );
        $this->assertFileDoesNotExist($this->userIni('a.example'));

        $this->accountScript('a.example/public_html/prepend.php');
        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M', 'auto_prepend_file' => '/var/www/a.example/public_html/prepend.php'],
        ])->assertNoContent();
        $this->assertSame("memory_limit=256M\nauto_prepend_file=/var/www/a.example/public_html/prepend.php\n", file_get_contents($this->userIni('a.example')));
    }

    /** A map read back and saved again with one change still saves, as for any other stored value. */
    public function test_a_stored_prepend_whose_file_has_gone_does_not_block_another_change(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "auto_prepend_file=/var/www/public_html/prepend.php\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['auto_prepend_file' => '/var/www/public_html/prepend.php', 'memory_limit' => '256M'],
        ])->assertNoContent();
    }

    /** `/` holds every document root, so it was accepted, and PHP opened any file the account's container can reach. */
    public function test_an_open_basedir_outside_the_home_is_a_422_on_both_editors_and_writes_nothing(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        foreach (['/', '/home', '/home/alice:/etc'] as $value) {
            $this->putJson('/api/domains/a.example/php-directives', ['settings' => ['open_basedir' => $value]])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['settings.open_basedir']);
            $this->putJson('/api/projects/alice/php/custom-ini-settings', ['php_version' => '8.2', 'settings' => ['open_basedir' => $value]])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['settings.open_basedir']);
        }
        $this->assertFileDoesNotExist($path);
        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', ['php_version' => '8.2', 'settings' => ['open_basedir' => '/home/alice:/tmp']])
            ->assertNoContent();
    }

    public function test_unknown_account_php_version_and_invalid_ini_do_not_write(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '5.6',
            'settings' => ['memory_limit' => '64M'],
        ])->assertStatus(422);
        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => "256M; no"],
        ])->assertStatus(422);
        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    public function test_account_ini_with_no_file_for_that_version_reads_as_an_empty_object(): void
    {
        $this->account();

        $response = $this->getJson('/api/projects/alice/php/custom-ini-settings?php_version=8.2');

        $response->assertOk();
        $this->assertSame('{"data":{}}', $response->getContent());
    }

    /** php.ini reads Off as "", On as "1" and E_ALL as a number; what is written is what reads back. */
    public function test_account_values_php_reads_as_something_else_are_written_and_read_as_given(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', '');
        $settings = self::valuesPhpNormalises();

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => $settings,
        ])->assertNoContent();

        $this->assertSame(self::asIni($settings), file_get_contents($this->accountIni('8.2')));
        $this->getJson('/api/projects/alice/php/custom-ini-settings?php_version=8.2')
            ->assertOk()
            ->assertExactJson(['data' => $settings]);
    }

    public function test_domain_values_php_reads_as_something_else_are_written_and_read_as_given(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        // expose_php is read only from php.ini, so a domain file refuses it (see the system_only test).
        $settings = array_diff_key(self::valuesPhpNormalises(), ['expose_php' => true]);

        $this->putJson('/api/domains/a.example/php-directives', ['settings' => $settings])->assertNoContent();

        $this->assertSame(self::asIni($settings), file_get_contents($this->userIni('a.example')));
        $this->getJson('/api/domains/a.example/php-directives')
            ->assertOk()
            ->assertExactJson(['data' => $settings]);
    }

    /** The account file is read as the domain file is: a section is not part of the map. */
    public function test_account_ini_comments_and_sections_are_omitted(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n; keep me\n[PATH=/home/alice]\nbar=1\n");

        $this->getJson('/api/projects/alice/php/custom-ini-settings?php_version=8.2')
            ->assertOk()
            ->assertExactJson(['data' => ['memory_limit' => '256M']]);
    }

    /**
     * The tenant writes this file, and PHP's own reading would expand `${NAME}` from core's environment and a constant
     * name to its value; read as written, neither reaches the answer.
     */
    public function test_a_tenant_file_reads_back_names_not_cores_values(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        putenv('PA_DIRECTIVES_PROBE=core-only-value');
        file_put_contents($this->userIni('a.example'), "error_log=\${PA_DIRECTIVES_PROBE}\nerror_reporting=PHP_VERSION\n");

        try {
            $response = $this->getJson('/api/domains/a.example/php-directives');
        } finally {
            putenv('PA_DIRECTIVES_PROBE');
        }

        $response->assertOk()->assertExactJson([
            'data' => ['error_log' => '${PA_DIRECTIVES_PROBE}', 'error_reporting' => 'PHP_VERSION'],
        ]);
        $this->assertStringNotContainsString('core-only-value', (string) $response->getContent());
    }

    /** A value PHP itself cannot read would stop it reading the whole file, so it is refused by its line. */
    public function test_a_value_php_cannot_read_is_refused_by_its_line(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['display_errors' => 'Off', 'error_log' => '/tmp/a"b'],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'settings' => 'Could not set php.ini directives. Invalid INI: PHP would not read "error_log=/tmp/a"b" as written.',
        ]);

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    /** PHP ignores a name it does not know without a word, so a typo would be stored and do nothing. */
    public function test_a_directive_name_php_does_not_know_is_a_422_unknown_field_and_writes_nothing(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=256M\n");

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memroy_limit' => '512M', 'session.gc_maxlifetme' => '60', 'max_execution_time' => '120'],
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'settings.memroy_limit')
            ->assertJsonPath('problems.0.code', 'unknown_field')
            ->assertJsonPath('problems.1.field', 'settings.session.gc_maxlifetme')
            ->assertJsonCount(2, 'problems');

        $this->assertSame("memory_limit=256M\n", file_get_contents($path));
    }

    /** PHP reads a .user.ini holding disable_functions without a word and never applies it, so the save protected nothing. */
    public function test_a_directive_php_takes_only_from_php_ini_is_a_422_system_only_on_a_domain_and_writes_nothing(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=256M\n");

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['disable_functions' => 'exec,system', 'memory_limit' => '512M', 'allow_url_fopen' => 'Off'],
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'settings.disable_functions')
            ->assertJsonPath('problems.0.code', 'system_only')
            ->assertJsonPath('problems.1.field', 'settings.allow_url_fopen')
            ->assertJsonCount(2, 'problems');
        $this->assertSame("memory_limit=256M\n", file_get_contents($path));

        // One already in the file as it is does not block another change; php.ini still takes it.
        file_put_contents($path, "disable_functions=exec\n");
        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['disable_functions' => 'exec', 'memory_limit' => '512M'],
        ])->assertNoContent();
        $this->assertSame("disable_functions=exec\nmemory_limit=512M\n", file_get_contents($path));
        $this->writeAccountIni('8.2', '');
        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['disable_functions' => 'exec,system'],
        ])->assertNoContent();
        $this->assertSame("disable_functions=exec,system\n", file_get_contents($this->accountIni('8.2')));
    }

    /** PHP's loose `==` takes "8" for "8.0" and "8.20" for "8.2", which names an lsphp that does not exist. */
    public function test_a_version_that_only_compares_equal_to_an_installed_one_is_refused(): void
    {
        file_put_contents($this->tmpRoot . '/engine/templates/user/default/project/php/versions-available', "8.3\n8.2\n8.0\n");
        $this->account();
        $this->domain('a.example', '/a.example/public_html');

        foreach (['8', '8.20', '8.3e0', '08.3'] as $version) {
            $this->putJson('/api/domains/a.example/php-version', ['version' => $version])
                ->assertStatus(422)
                ->assertJsonValidationErrors('version');
            $this->putJson('/api/projects/alice/php/custom-ini-settings', [
                'php_version' => $version,
                'settings' => ['memory_limit' => '64M'],
            ])->assertStatus(422)->assertJsonValidationErrors('php_version');
        }

        $this->assertNull(Domain::findByName('a.example')->getDetails()['php_version'] ?? null);
        foreach (['8', '8.20', '8.3e0', '08.3'] as $version) {
            $this->assertFileDoesNotExist($this->accountIni($version));
        }
    }

    public function test_a_body_key_other_than_settings_is_a_422_unknown_field(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M'],
            'bogus' => 1,
        ])->assertStatus(422)
            ->assertJsonPath('problems.0.field', 'bogus')
            ->assertJsonPath('problems.0.code', 'unknown_field');

        $this->assertFileDoesNotExist($this->userIni('a.example'));
    }

    /**
     * A name already in the file is saved again as it is, so a map read back with one change still saves; a directive
     * of an extension the engine's own PHP does not load may be one the account's PHP has.
     */
    public function test_a_stored_name_and_one_of_an_extension_the_engine_lacks_are_written(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "legacy_typo=1\n");

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['legacy_typo' => '1', 'zzpaext.mode' => 'debug', 'memory_limit' => '256M'],
        ])->assertNoContent();

        $this->assertSame("legacy_typo=1\nzzpaext.mode=debug\nmemory_limit=256M\n", file_get_contents($path));
    }

    public function test_a_domain_value_php_cannot_read_is_a_422_naming_the_directive_and_writes_nothing(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.2');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=256M\n");

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => 'banana', 'max_execution_time' => '120'],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'settings.memory_limit' => 'memory_limit: "banana" is not a valid value. It takes a size: a whole number of bytes, '
                . 'optionally followed by K, M or G, for example 256M, or -1 for no limit.',
        ])->assertJsonMissingValidationErrors('settings.max_execution_time');

        $this->assertSame("memory_limit=256M\n", file_get_contents($path));
        $this->assertSame(0, $this->handlerSignals());
        $this->assertSame(0, $this->scriptCount(FpmStack::reloadScript('8.2')));
    }

    public function test_an_account_value_php_cannot_read_is_a_422_naming_the_directive_and_writes_nothing(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '512M', 'max_execution_time' => '30s', 'display_errors' => 'maybe'],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'settings.max_execution_time' => 'max_execution_time: "30s" is not a valid value. It takes a whole number, for example 300.',
            'settings.display_errors',
        ])->assertJsonMissingValidationErrors('settings.memory_limit');

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    /** A map read back and saved with one change must still save when it carries a value from before the check. */
    public function test_a_value_already_stored_is_kept_and_a_changed_one_is_checked(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=banana\n");
        $this->writeAccountIni('8.2', "upload_max_filesize=64MB\n");

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => 'banana', 'max_execution_time' => '120'],
        ])->assertNoContent();
        $this->assertSame("memory_limit=banana\nmax_execution_time=120\n", file_get_contents($path));
        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => 'apple'],
        ])->assertStatus(422)->assertJsonValidationErrors('settings.memory_limit');

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['upload_max_filesize' => '64MB', 'post_max_size' => '128M'],
        ])->assertNoContent();
        $this->assertSame("upload_max_filesize=64MB\npost_max_size=128M\n", file_get_contents($this->accountIni('8.2')));
    }

    /** @return array<string, string> */
    private static function valuesPhpNormalises(): array
    {
        return [
            'display_errors' => 'Off',
            'log_errors' => 'On',
            'html_errors' => 'false',
            'implicit_flush' => 'true',
            'expose_php' => 'no',
            'short_open_tag' => 'yes',
            'auto_prepend_file' => 'None',
            'error_reporting' => 'E_ALL & ~E_DEPRECATED',
            'memory_limit' => '256M',
        ];
    }

    /** @param  array<string, string>  $settings */
    private static function asIni(array $settings): string
    {
        $lines = '';
        foreach ($settings as $key => $value) {
            $lines .= "{$key}={$value}\n";
        }

        return $lines;
    }

    /** The domain-level tools change nothing a dind app reads, so they refuse too. */
    public function test_domain_directives_and_version_on_a_dind_project_are_422_and_write_nothing(): void
    {
        $this->account('dind');
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=256M\n");

        $this->getJson('/api/domains/a.example/php-directives')->assertStatus(422);
        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '64M'],
        ])->assertStatus(422);
        $this->putJson('/api/domains/a.example/php-version', ['version' => '8.2'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('version');

        $this->assertSame("memory_limit=256M\n", file_get_contents($path));
        // The domain was not switched: the request never got past the guard.
        $this->assertNull(Domain::findByName('a.example')->getDetails()['php_version'] ?? null);
    }

    /** GET reported 8.4 for a dind domain whose PUT is a 422; it answers what PUT would accept. */
    public function test_a_dind_domain_reports_no_php_version_and_a_php_hosting_one_its_own(): void
    {
        $this->account('dind');
        $this->domain('a.example', '/a.example/public_html', phpVersion: '8.4');

        $this->getJson('/api/domains/a.example/php-version')->assertOk()->assertExactJson(['data' => null]);

        $alice = User::findByUsername('alice');
        $this->assertNotNull($alice);
        $alice->setDetails(['template' => 'default']);
        $alice->save();
        $this->domain('b.example', '/b.example/public_html', phpVersion: '8.4');

        $this->getJson('/api/domains/b.example/php-version')->assertOk()->assertExactJson(['data' => '8.4']);
    }

    public function test_account_ini_on_a_dind_project_is_a_422_and_writes_nothing(): void
    {
        $this->account('dind');
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        $this->getJson('/api/projects/alice/php/custom-ini-settings?php_version=8.2')
            ->assertStatus(422)
            ->assertJsonValidationErrors('project');
        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['memory_limit' => '64M'],
        ])->assertStatus(422)->assertJsonValidationErrors('project');

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->handlerCount('8.2'));
    }

    /**
     * Two version changes of one account sent together rewrote and restarted its handler services over each other and
     * left the site with no PHP worker; the second is refused while the first runs, and changes nothing.
     */
    public function test_a_php_version_change_while_another_runs_for_the_account_is_a_409_and_changes_nothing(): void
    {
        $user = $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.3');
        $this->makeDocumentRoot('a.example');

        $running = Cache::lock(DomainPhpVersion::lockKey($user), DomainPhpVersion::LOCK_SECONDS);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/domains/a.example/php-version', ['version' => '8.2'])
                ->assertStatus(409)
                ->assertJsonPath('message', DomainPhpVersion::CONFLICT);
        } finally {
            $running->release();
        }

        $domain = Domain::query()->where('domain', 'a.example')->firstOrFail();
        $this->assertSame('8.3', $domain->getDetails()['php_version'] ?? null);
        $this->assertSame([], $this->journal(), 'nothing was run on the host');
    }

    /**
     * A change whose php-fpm worker is killed mid-request never releases its lock, so a lock whose process is gone is
     * taken over.
     */
    public function test_a_php_version_lock_whose_holder_died_is_taken_over_and_a_live_one_is_not(): void
    {
        $user = $this->account();
        $this->assertTrue(Cache::lock(DomainPhpVersion::lockKey($user), DomainPhpVersion::LOCK_SECONDS, getmypid().':0')->get());

        $taken = DomainPhpVersion::take($user);

        $this->assertNotNull($taken);
        $this->assertNull(DomainPhpVersion::take($user), 'a holder that still runs keeps it');
        $taken->release();
    }

    /** The switch's rebuild would write over a version change made meanwhile. */
    public function test_a_php_version_change_while_the_php_webserver_is_switched_is_a_409_and_changes_nothing(): void
    {
        $user = $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.3');
        $this->makeDocumentRoot('a.example');
        $this->system->switching = true;

        $this->putJson('/api/domains/a.example/php-version', ['version' => '8.2'])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'webserver_switching');

        $domain = Domain::query()->where('domain', 'a.example')->firstOrFail();
        $this->assertSame('8.3', $domain->getDetails()['php_version'] ?? null);
        $this->assertSame([], $this->journal(), 'nothing was run on the host');
        $lock = Cache::lock(DomainPhpVersion::lockKey($user), 1);
        $this->assertTrue($lock->get(), 'and no lock is left behind');
        $lock->release();
    }

    public function test_a_refused_php_version_change_takes_no_lock(): void
    {
        $user = $this->account();
        $this->domain('a.example', '/a.example/public_html', [], '8.3');

        $this->putJson('/api/domains/a.example/php-version', ['version' => '5.6'])->assertUnprocessable();

        $lock = Cache::lock(DomainPhpVersion::lockKey($user), 1);
        $this->assertTrue($lock->get());
        $lock->release();
    }

    /**
     * The web server hands PHP the site's files at /home/<user>/... (nginx here, as with LiteSpeed, OpenLiteSpeed and
     * Apache), so open_basedir must hold that path: `/var/www` alone is refused, `/home/alice` passes.
     */
    public function test_a_domain_open_basedir_has_to_hold_the_document_root_as_the_web_server_hands_it_to_php(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');

        $refused = $this->putJson('/api/domains/a.example/php-directives', ['settings' => ['open_basedir' => '/var/www']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['settings.open_basedir']);
        $this->assertStringContainsString('(/home/alice/a.example/public_html)', (string) ($refused->json('errors')['settings.open_basedir'][0] ?? ''));
        $this->assertFileDoesNotExist($path);

        $this->putJson('/api/domains/a.example/php-directives', ['settings' => ['open_basedir' => '/home/alice:/tmp']])
            ->assertNoContent();
        $this->assertSame("open_basedir=/home/alice:/tmp\n", file_get_contents($path));
    }

    /** Apache in the account's own container (nginx-proxy without a shared PHP server) serves the site from /var/www. */
    public function test_open_basedir_behind_the_in_container_apache_holds_the_var_www_document_root(): void
    {
        $this->setCurrentWebserver('nginx-proxy');
        $this->setCurrentPhpServer(null);
        try {
            $this->account();
            $this->domain('a.example', '/a.example/public_html');
            $this->makeDocumentRoot('a.example');

            $this->putJson('/api/domains/a.example/php-directives', ['settings' => ['open_basedir' => '/home/alice']])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['settings.open_basedir']);
            $this->putJson('/api/domains/a.example/php-directives', ['settings' => ['open_basedir' => '/var/www']])
                ->assertNoContent();
        } finally {
            $this->setCurrentPhpServer(null);
        }
    }

    /**
     * PHP refuses the whole php.ini over such a value, taking every site of the account down, so the save refuses it.
     */
    public function test_an_account_value_over_4096_bytes_is_a_422_naming_the_directive_and_writes_nothing(): void
    {
        $this->account();
        $this->writeAccountIni('8.2', "memory_limit=256M\n");

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['user_agent' => str_repeat('A', 4097)],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'settings.user_agent' => 'user_agent: the value is 4097 bytes long; a PHP setting takes at most 4096 bytes.',
        ]);

        $this->assertSame("memory_limit=256M\n", file_get_contents($this->accountIni('8.2')));
        $this->assertSame(0, $this->restartCount('8.2'));

        $this->putJson('/api/projects/alice/php/custom-ini-settings', [
            'php_version' => '8.2',
            'settings' => ['user_agent' => str_repeat('A', 4096)],
        ])->assertNoContent();
    }

    public function test_a_domain_value_over_4096_bytes_is_a_422_naming_the_directive_and_writes_nothing(): void
    {
        $this->account();
        $this->domain('a.example', '/a.example/public_html');
        $this->makeDocumentRoot('a.example');
        $path = $this->userIni('a.example');
        file_put_contents($path, "memory_limit=256M\n");

        $this->putJson('/api/domains/a.example/php-directives', [
            'settings' => ['memory_limit' => '256M', 'user_agent' => str_repeat('é', 2049)],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'settings.user_agent' => 'user_agent: the value is 4098 bytes long; a PHP setting takes at most 4096 bytes.',
        ]);

        $this->assertSame("memory_limit=256M\n", file_get_contents($path));
    }

    /** The vhost reads open_basedir from the file just written, and PHP starts again only once it has. */
    public function test_an_open_basedir_change_reaches_the_vhosts_before_the_handler_and_nothing_else_does(): void
    {
        $this->account();
        $this->domain('alice.example', '/alice.example/public_html', phpVersion: '8.3');
        $this->makeDocumentRoot('alice.example');
        $followed = [];
        $webserver = $this->createStub(Webserver::class);
        $webserver->method('phpServingWebserver')->willReturn('nginx');
        $webserver->method('followOpenBasedir')->willReturnCallback(function (User $user) use (&$followed): void {
            $followed[] = [$user->username, @file_get_contents($this->userIni('alice.example')), @file_get_contents($this->accountIni('8.3')), $this->reloadCount('8.3')];
        });
        $this->system->webserver = $webserver;
        $this->writeAccountIni('8.3', '');
        $limit = '/home/alice/alice.example/public_html:/tmp';

        $this->putJson('/api/domains/alice.example/php-directives', ['settings' => ['memory_limit' => '64M']])->assertNoContent();
        $this->assertSame([], $followed);

        $this->putJson('/api/domains/alice.example/php-directives', ['settings' => ['open_basedir' => $limit]])->assertNoContent();
        $this->putJson('/api/domains/alice.example/php-directives', ['settings' => []])->assertNoContent();
        $this->putJson('/api/projects/alice/php/custom-ini-settings', ['php_version' => '8.3', 'settings' => ['open_basedir' => $limit]])->assertNoContent();

        $this->assertSame([
            ['alice', "open_basedir={$limit}\n", '', 0],
            ['alice', false, '', 0],
            ['alice', false, "open_basedir={$limit}\n", 0],
        ], $followed);
        $this->assertSame(1, $this->reloadCount('8.3'));
    }

    private function account(string $template = 'default'): User
    {
        $user = new User();
        $user->username = 'alice';
        $user->domain = 'alice.test';
        $user->password = 'secret';
        $user->setDetails([
            'template' => $template,
            'UID' => 1001,
            'GID' => 1001,
        ]);
        $user->save();

        return $user;
    }

    /**
     * @param array<int, string> $aliases
     */
    private function domain(string $name, string $documentRoot, array $aliases = [], ?string $phpVersion = null): Domain
    {
        $user = User::findByUsername('alice');
        $this->assertNotNull($user);

        $domain = new Domain();
        $domain->user_id = $user->id;
        $domain->domain = $name;
        $domain->type = 'main';
        $details = [
            'document_root' => $documentRoot,
            'aliases' => $aliases,
        ];
        if ($phpVersion !== null) {
            $details['php_version'] = $phpVersion;
        }
        $domain->setDetails($details);
        $domain->save();

        return $domain;
    }

    private function makeDocumentRoot(string $domain): void
    {
        mkdir($this->home() . '/' . $domain . '/public_html', 0777, true);
    }

    private function userIni(string $domain): string
    {
        return $this->home() . '/' . $domain . '/public_html/.user.ini';
    }

    private function accountScript(string $relative): void
    {
        $this->pinHome();
        $path = $this->home() . '/' . $relative;
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, "<?php\n");
    }

    /** /var/www is the home the account names, /home/<user> unless it records another: here, the test's own. */
    private function pinHome(): void
    {
        $user = User::findByUsername('alice');
        $this->assertNotNull($user);
        $user->setDetails([...$user->getDetails(), 'home_dir' => $this->home()]);
        $user->save();
    }

    private function home(): string
    {
        return $this->tmpRoot . '/home/alice';
    }

    private function writeAccountIni(string $version, string $contents): void
    {
        $dir = dirname($this->accountIni($version));
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($this->accountIni($version), $contents);
    }

    private function accountIni(string $version): string
    {
        return $this->tmpRoot . "/engine/users/alice/php/{$version}/custom.ini";
    }

    /** Anything that would stop or replace the handler's processes: a restart entrypoint or a signal. */
    private function handlerSignals(): int
    {
        $count = 0;
        foreach ($this->journal() as $command) {
            $line = implode(' ', $command);
            foreach (['entrypoint-runner', 'pkill', 'pgrep', 'kill'] as $signal) {
                if (str_contains($line, $signal)) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    private function restartCount(string $version): int
    {
        return $this->scriptCount($this->restartScript($version));
    }

    private function reloadCount(string $version): int
    {
        return $this->scriptCount(FpmStack::reloadConfigScript($version));
    }

    /** A restart or a reload: either one makes the handler read the version's ini again. */
    private function handlerCount(string $version): int
    {
        return $this->restartCount($version) + $this->reloadCount($version);
    }

    private function restartScript(string $version): string
    {
        // The account has no services/, so it is on the runner.
        return FpmStack::restartScript(
            new RunnerServiceManager(new PhpHosting(new ProjectAggregate(new System(), new User()))),
            $version
        );
    }

    private function scriptCount(string $script): int
    {
        $count = 0;
        foreach ($this->journal() as $command) {
            if (in_array($script, $command, true)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return list<array<int, string>>
     */
    private function journal(): array
    {
        /** @var System&object{processJournal: list<array<int, string>>} $system */
        $system = $this->system;

        return $system->processJournal;
    }

    private function fakeSystem(string $root): System
    {
        return new class ($root) extends System {
            /** @var list<array<int, string>> */
            public array $processJournal = [];

            /** Whether a PHP webserver switch is running. */
            public bool $switching = false;

            /** The webserver facade this host answers with, when a test needs its own. */
            public ?Webserver $webserver = null;

            public function webserver(): Webserver
            {
                return $this->webserver ?? parent::webserver();
            }

            /** A script that fails when run, as a restart does while a switch rebuilds the account. */
            public ?string $failing = null;

            public function __construct(private string $root)
            {
            }

            public function isChangeWebserverScriptRunning(): bool
            {
                return $this->switching;
            }

            public function engineDirPath(): string
            {
                return $this->root . '/engine';
            }

            public function homesDirPath(): string
            {
                return $this->root . '/home';
            }

            public function fileExists(string $path): bool
            {
                return is_file($path);
            }

            public function directoryExists(string $path): bool
            {
                return is_dir($path);
            }

            public function fileGetContents(string $path): string
            {
                $contents = file_get_contents($path);
                if ($contents === false) {
                    throw new \RuntimeException('Unreadable file.');
                }

                return $contents;
            }

            public function runProcess(string|array $cmd, array $env = [], int $timeout = 600): Process
            {
                $args = is_array($cmd) ? $cmd : [$cmd];
                $this->processJournal[] = $args;
                $command = LocalRoot::plain(($args[0] ?? null) === 'bash' ? array_slice($args, 5) : $args);
                if (($args[0] ?? null) === 'bash' && ($command[0] ?? null) === 'sh' && isset($args[4])) {
                    copy($args[4], $command[4]);
                }
                if (($command[0] ?? null) === 'rm') {
                    $path = $command[array_key_last($command)];
                    if (is_string($path) && is_file($path)) {
                        unlink($path);
                    }
                }
                $values = LocalRoot::action($args) === 'account.isFile' ? LocalRoot::values($args) : [];
                $exitCode = $values !== [] && ! is_file((string) end($values)) ? 1 : 0;
                if ($this->failing !== null && in_array($this->failing, $args, true)) {
                    $exitCode = 1;
                }

                return new class ($exitCode) extends Process {
                    public function __construct(private int $exitCode)
                    {
                        parent::__construct(['true']);
                    }

                    public function getExitCode(): ?int
                    {
                        return $this->exitCode;
                    }

                    public function isSuccessful(): bool
                    {
                        return $this->exitCode === 0;
                    }

                    public function getOutput(): string
                    {
                        return '';
                    }

                    public function getErrorOutput(): string
                    {
                        return '';
                    }
                };
            }
        };
    }

    private function setCurrentPhpServer(?string $phpServer): void
    {
        $property = (new ReflectionClass(Webserver::class))->getProperty('currentPhpServer');
        $property->setValue(null, $phpServer);
    }

    private function setCurrentWebserver(?string $webserver): void
    {
        $property = (new ReflectionClass(Webserver::class))->getProperty('currentWebserver');
        $property->setValue(null, $webserver);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
