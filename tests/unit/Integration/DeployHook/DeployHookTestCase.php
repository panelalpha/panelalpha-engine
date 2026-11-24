<?php

namespace Tests\Integration\DeployHook;

use App\Lib\Ssl\EngineCertificate;
use App\Models\DeployHook;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\TaskSchema;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The hook tables, the users they hang off and the tasks a create queues, on an in-memory sqlite
 * database: the real migrations, run by hand against the test's connection
 * (production is a MySQL this suite must not touch).
 */
abstract class DeployHookTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('k', 32)),
            'app.url' => 'https://' . TestNetwork::public(10),
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => true,
        ]);
        $this->app->forgetInstance('encrypter');
        $this->app->instance(EngineCertificate::class, new EngineCertificate(new CertificateEngine()));
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        DB::setDefaultConnection('sqlite');

        foreach ([
            '2014_10_12_000000_create_users_table.php',
            '2025_09_29_121922_add_status_to_users_table.php',
            '2026_09_04_180000_add_staging_to_users_table.php',
            '2026_09_21_000000_create_deploy_hooks_tables.php',
            '2026_09_22_000000_add_pending_delivery_to_deploy_hooks_table.php',
            '2026_09_23_000000_add_diagnostics_to_deploy_hooks_tables.php',
            '2026_10_08_000000_create_hook_payload_digests_table.php',
            '2026_10_09_000000_add_provider_registration_to_deploy_hooks_table.php',
            '2026_10_16_000000_add_signature_seen_to_deploy_hooks_table.php',
        ] as $migration) {
            (require base_path('database/migrations/' . $migration))->up();
        }

        TaskSchema::migrate();
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('task_logs');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('hook_payload_digests');
        Schema::dropIfExists('hook_deliveries');
        Schema::dropIfExists('deploy_hooks');
        Schema::dropIfExists('users');
        parent::tearDown();
    }

    /**
     * A project whose Deploy-managed checkout tracks `$branch`.
     *
     * @param array<string, mixed> $details
     */
    protected function user(string $branch = 'main', array $details = [], string $username = 'alice'): User
    {
        /** @var User */
        return User::create([
            'username' => $username,
            'domain' => $username . '.example.test',
            'details' => array_merge([
                'template' => 'dind',
                'git_repo' => 'https://github.com/octocat/Hello-World.git',
                'git_branch' => $branch,
            ], $details),
        ]);
    }

    /**
     * A project with no Deploy-managed repository whose `public_html` is a
     * Site Git checkout tracking `$branch`.
     */
    protected function siteGitUser(string $branch = 'main', string $username = 'alice'): User
    {
        return $this->user($branch, [
            'git_repo' => '',
            'git_branch' => null,
            'site_git' => ['public_html' => [
                'repo_url' => 'https://github.com/octocat/Hello-World.git',
                'branch' => $branch,
                'token' => null,
            ]],
        ], $username);
    }

    protected function hook(User $user, string $secret = 'a-shared-secret-of-some-length', string $pathKey = 'project'): DeployHook
    {
        $hook = new DeployHook([
            'user_id' => $user->id,
            'path_key' => $pathKey,
            'public_id' => DeployHook::newPublicId(),
        ]);
        $hook->setSecret($secret);
        $hook->save();

        return $hook;
    }
}
