<?php

namespace Tests\Integration\System\Project\Dind\Strategy;

use App\Lib\Host\HostMemory;
use App\Lib\Host\HostMemoryProbe;
use App\Lib\Project\NewProjectDetails;
use App\Models\User;
use App\System\Project as ProjectAggregate;
use App\System\Project\Dind;
use App\System\Project\Dind\Strategy\AccountSecrets;
use Illuminate\Support\Facades\Facade;
use Tests\Integration\System\Project\LocalHostSystem;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * The secrets a deploy generates for a project: a project created with a salt derives them from it, so one that takes
 * a deleted project's name does not get the deleted one's; a project created before salts derives what it always did.
 */
class AccountSecretsTest extends TestCase
{
    use InMemoryDatabase;

    private const PURPOSES = [
        AccountSecrets::INSTANCE_SECRET,
        AccountSecrets::SECRET_KEY_BASE,
        'compose-placeholders',
        'sidecar-passwords',
    ];

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        Facade::clearResolvedInstances();
        HostMemoryProbe::fake(new HostMemory(8192));
        $this->root = sys_get_temp_dir().'/pa-account-secrets-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/home', 0777, true);
    }

    protected function tearDown(): void
    {
        HostMemoryProbe::fake(null);
        exec('rm -rf '.escapeshellarg($this->root));
        parent::tearDown();
    }

    public function test_a_project_without_a_salt_derives_exactly_the_values_it_had_before(): void
    {
        $secrets = $this->secretsOf($this->makeUser('alice', ['template' => 'dind', 'mysql_prefix' => 'alice_']));

        foreach (self::PURPOSES as $purpose) {
            $this->assertSame(hash_hmac('sha256', $purpose.':alice', (string) config('app.key')), $secrets->for($purpose), $purpose);
        }
        $this->assertSame(hash_hmac('sha256', 'instance-secret:alice', (string) config('app.key')), $secrets->instanceSecret());
        $this->assertSame(hash_hmac('sha256', 'rails-secret-key-base:alice', (string) config('app.key')), $secrets->generatedSecretKeyBase());
    }

    public function test_two_projects_created_one_after_another_under_one_name_get_different_secrets(): void
    {
        $first = $this->createdProject('alice');
        $before = $this->allSecrets($first);
        $first->delete();

        $after = $this->allSecrets($this->createdProject('alice'));

        foreach (self::PURPOSES as $purpose) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $after[$purpose]);
            $this->assertNotSame($before[$purpose], $after[$purpose], $purpose);
            $this->assertNotSame(AccountSecrets::ofAccount('alice', [], $purpose), $after[$purpose], $purpose);
        }
    }

    public function test_a_project_keeps_its_secrets_across_reads(): void
    {
        $project = $this->createdProject('alice');

        $this->assertSame($this->allSecrets($project), $this->allSecrets(User::findOrFail($project->id)));
    }

    public function test_a_copy_derives_its_secrets_from_a_salt_of_its_own(): void
    {
        $live = $this->createdProject('live');

        $copy = $this->makeUser('stg', [...$live->detailsForCopiedProject('stg'), 'template' => 'dind']);

        $liveSalt = AccountSecrets::saltIn($live->getDetails());
        $copySalt = AccountSecrets::saltIn($copy->getDetails());
        $this->assertNotNull($copySalt);
        $this->assertNotSame($liveSalt, $copySalt);
        $this->assertNotSame(
            AccountSecrets::ofAccount('stg', [AccountSecrets::SALT_DETAIL => $liveSalt], AccountSecrets::INSTANCE_SECRET),
            $this->secretsOf($copy)->instanceSecret(),
        );
    }

    private function createdProject(string $username): User
    {
        return $this->makeUser($username, [...NewProjectDetails::build(['username' => $username], [], []), 'template' => 'dind']);
    }

    /** @return array<string, string> */
    private function allSecrets(User $project): array
    {
        $secrets = $this->secretsOf($project);

        return array_combine(self::PURPOSES, array_map($secrets->for(...), self::PURPOSES));
    }

    private function secretsOf(User $project): AccountSecrets
    {
        $runtime = (new ProjectAggregate(new LocalHostSystem($this->root, $this->root.'/home'), $project))->runtime();
        $this->assertInstanceOf(Dind::class, $runtime);

        return new AccountSecrets($runtime);
    }
}
