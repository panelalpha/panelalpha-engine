<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Limits\ResourceLimit;
use App\Models\FtpAccount;
use App\Models\User;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/** /projects/{project}/ftp-accounts: an account is created, changed and removed on the FTP server and in the database together. */
class FtpAccountHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker;
        $this->alice = $this->makeUser('alice', ['template' => 'default', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_the_accounts_of_a_project_are_listed(): void
    {
        $this->account('deploy@shop.test');

        $this->getJson('/api/projects/alice/ftp-accounts')
            ->assertOk()
            ->assertJsonPath('data.0.user', 'deploy@shop.test')
            ->assertJsonPath('data.0.directory', '/');
    }

    public function test_a_directory_that_is_not_in_the_home_is_refused_before_the_server_is_asked(): void
    {
        $this->postJson('/api/projects/alice/ftp-accounts', [
            'user' => 'deploy',
            'domain' => 'shop.test',
            'password' => 'secret-pass-1',
            'directory' => '/no-such-dir-'.bin2hex(random_bytes(4)),
            'quota' => 100,
        ])
            ->assertUnprocessable()
            ->assertJsonPath('errors.directory.0', 'The directory must be an existing directory inside the project home.');

        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertSame([], $this->broker->requests());
    }

    /** Still being created, with no Linux user and no home yet: the refusal blamed a `directory` the caller never sent. */
    public function test_an_account_on_a_project_still_being_created_is_refused_as_such(): void
    {
        $fresh = $this->makeUser('fresh', ['template' => 'default'], 'fresh.test');
        $fresh->status = 'pending';
        $fresh->save();
        $this->makeMainDomain($fresh, 'fresh.test');

        $this->postJson('/api/projects/fresh/ftp-accounts', ['user' => 'f1', 'domain' => 'fresh.test', 'password' => 'secret-pass-1'])
            ->assertStatus(409)
            ->assertJsonPath('message', "Project 'fresh' has no Linux user yet: it is still being created. Try again once its create task has finished.");
        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertSame([], $this->broker->requests());
    }

    public function test_a_domain_the_project_does_not_hold_is_refused(): void
    {
        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'other.test', 'password' => 'secret-pass-1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Invalid value.');

        $this->assertSame([], $this->broker->requests());
    }

    public function test_a_taken_login_is_refused(): void
    {
        $this->account('deploy@shop.test');

        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user.0', 'User already exists.');
    }

    public function test_the_domain_is_taken_as_the_project_holds_it_whatever_its_case(): void
    {
        $this->account('deploy@shop.test');

        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'SHOP.Test', 'password' => 'secret-pass-1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user.0', 'User already exists.');
        $this->assertSame([], $this->broker->requests());
    }

    /** pure-ftpd tells the two apart, so both were created and each password opened a different account. */
    public function test_a_login_taken_in_another_letter_case_is_refused(): void
    {
        $this->account('deploy@shop.test');

        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'DEPLOY', 'domain' => 'shop.test', 'password' => 'secret-pass-1'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.user.0', 'User already exists.');

        $this->assertSame(1, FtpAccount::query()->count());
        $this->assertSame([], $this->broker->requests());
    }

    /** An empty password sent alone answered success and the old password still logged in. */
    public function test_an_update_with_only_an_empty_password_is_refused(): void
    {
        $this->account('deploy@shop.test', ['unlimited_quota' => false, 'quota' => 50]);

        foreach ([['password' => ''], ['password' => null], []] as $body) {
            $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', $body)
                ->assertUnprocessable()
                ->assertJsonPath('errors.password.0', 'Enter a new password, or a quota to change.');
        }

        $this->assertSame([], $this->broker->requests());
    }

    /**
     * pure-pw reads the password as a line: a line break failed the create with a 500. A tab or CR was
     * stored, and pure-ftpd refused every login with it.
     */
    public function test_a_password_with_a_control_character_is_refused_before_the_server_is_asked(): void
    {
        $this->account('deploy@shop.test');

        foreach (["abcdefg\nh", "abcdefg\th", "abcdefg\rh", "abcdefgh\x7F"] as $password) {
            $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'other', 'domain' => 'shop.test', 'password' => $password])
                ->assertUnprocessable()
                ->assertJsonPath('errors.password.0', 'Password cannot contain a tab, a line break or another control character.');
            $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', ['password' => $password])
                ->assertUnprocessable()
                ->assertJsonPath('errors.password.0', 'Password cannot contain a tab, a line break or another control character.');
        }

        $this->assertSame(1, FtpAccount::query()->count());
        $this->assertSame([], $this->broker->requests());
    }

    /**
     * The broker refuses a control character, which must not reach it as a 500; pure-pw stores a colon as `_`, so the
     * login would open an empty sibling folder.
     */
    public function test_a_directory_with_a_colon_or_a_control_character_is_refused_before_the_server_is_asked(): void
    {
        foreach (["/shop.test/public_html/foo\nbar", "/shop.test/public_html/foo\tbar", "/foo\rbar", '/shop.test/public_html/a:b'] as $directory) {
            $this->postJson('/api/projects/alice/ftp-accounts', [
                'user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1', 'directory' => $directory, 'unlimited_quota' => true,
            ])
                ->assertUnprocessable()
                ->assertJsonPath('errors.directory.0', 'Directory cannot contain a colon, a tab, a line break or another control character.');
        }

        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertSame([], $this->broker->requests());
    }

    public function test_an_update_of_the_quota_alone_keeps_the_password(): void
    {
        $this->account('deploy@shop.test', ['unlimited_quota' => false, 'quota' => 50]);

        $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', ['password' => '', 'unlimited_quota' => true])
            ->assertOk()
            ->assertJsonPath('data.details.unlimited_quota', true);
    }

    public function test_an_account_over_the_limit_is_refused(): void
    {
        $this->alice->setLimit(ResourceLimit::byKey('ftp_accounts_limit'), 1);
        $this->alice->save();
        $this->account('first@shop.test');

        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1'])
            ->assertUnprocessable()
            ->assertJsonPath('error_type', 'ftp_accounts_limit_reached')
            ->assertJsonPath('message', 'FTP accounts limit of 1 reached.');
    }

    public function test_an_unknown_project_is_not_found(): void
    {
        $this->getJson('/api/projects/nobody/ftp-accounts')->assertNotFound()->assertExactJson(['message' => 'Project not found']);
        $this->postJson('/api/projects/nobody/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1'])
            ->assertNotFound();
    }

    public function test_an_update_without_a_quota_keeps_the_current_one(): void
    {
        $this->account('deploy@shop.test', ['unlimited_quota' => false, 'quota' => 50]);

        $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', ['password' => 'new-secret-pass'])
            ->assertOk()
            ->assertJsonPath('data.details.quota', 50)
            ->assertJsonPath('data.details.unlimited_quota', false);
        $this->assertStringContainsString('deploy@shop.test', implode(' ', array_merge(...$this->broker->requests())));
    }

    public function test_a_boolean_quota_is_refused_not_read_as_one_megabyte(): void
    {
        $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1', 'quota' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quota');
        $this->account('deploy@shop.test', ['unlimited_quota' => false, 'quota' => 50]);
        $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', ['quota' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quota');

        $this->assertSame([], $this->broker->requests());
    }

    /**
     * "Unlimited Quota" unticked with the quota left empty created an unlimited account, and
     * `unlimited_quota: false` alone turned a 2 MB account unlimited.
     */
    public function test_a_limited_account_without_a_quota_is_refused(): void
    {
        foreach ([[], ['quota' => null], ['quota' => '']] as $quota) {
            $this->postJson('/api/projects/alice/ftp-accounts', ['user' => 'deploy', 'domain' => 'shop.test', 'password' => 'secret-pass-1', 'unlimited_quota' => false, ...$quota])
                ->assertUnprocessable()
                ->assertJsonPath('errors.quota.0', 'Enter a quota in MB, or send unlimited_quota true for an account without one.');
        }
        $this->assertSame(0, FtpAccount::query()->count());

        $this->account('limited@shop.test', ['unlimited_quota' => false, 'quota' => 2]);
        $this->putJson('/api/projects/alice/ftp-accounts/limited@shop.test', ['unlimited_quota' => false])
            ->assertUnprocessable()
            ->assertJsonPath('errors.quota.0', 'Enter a quota in MB, or send unlimited_quota true for an account without one.');

        $this->assertSame(2, FtpAccount::query()->first()?->getDetails()['quota']);
        $this->assertSame([], $this->broker->requests());
    }

    public function test_an_update_with_a_quota_replaces_it(): void
    {
        $this->account('deploy@shop.test', ['unlimited_quota' => true, 'quota' => -1]);

        $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', ['quota' => 200])
            ->assertOk()
            ->assertJsonPath('data.details.quota', 200)
            ->assertJsonPath('data.details.unlimited_quota', false);
        $this->assertSame(200, FtpAccount::query()->first()?->getDetails()['quota']);
    }

    public function test_an_account_is_deleted_from_the_server_and_the_database(): void
    {
        $this->account('deploy@shop.test');

        $this->deleteJson('/api/projects/alice/ftp-accounts/deploy@shop.test')->assertOk()->assertJsonPath('data.user', 'deploy@shop.test');

        $this->assertSame(0, FtpAccount::query()->count());
        $this->assertNotSame([], $this->broker->requests());
    }

    /** pure-ftpd cannot make its counter in the root-owned home, so the engine makes it. */
    public function test_a_quota_set_on_an_account_with_the_whole_home_looks_after_its_counter(): void
    {
        $this->account('deploy@shop.test');

        $this->putJson('/api/projects/alice/ftp-accounts/deploy@shop.test', ['quota' => 1, 'unlimited_quota' => false])->assertOk();

        $this->assertContains(
            '/alice/.ftpquota',
            array_map(static fn (array $values): string => substr((string) end($values), -strlen('/alice/.ftpquota')), $this->broker->valuesOf('files.isFile')),
        );
    }

    /** The counter pure-ftpd left kept the directory from being removed over FTP. */
    public function test_the_last_account_of_a_directory_takes_its_quota_counter_with_it(): void
    {
        $this->account('first@shop.test', directory: '/public_html');
        $this->account('second@shop.test', directory: '/public_html');

        $this->deleteJson('/api/projects/alice/ftp-accounts/first@shop.test')->assertOk();
        $this->assertSame([], $this->broker->valuesOf('account.removeIfExists'), 'another account still counts in it');

        $this->deleteJson('/api/projects/alice/ftp-accounts/second@shop.test')->assertOk();
        $removed = $this->broker->valuesOf('account.removeIfExists');
        $this->assertCount(1, $removed);
        $this->assertStringEndsWith('/alice/public_html/.ftpquota', (string) end($removed[0]));
    }

    public function test_an_unknown_account_is_not_found_and_the_answer_says_how_one_is_named(): void
    {
        $this->putJson('/api/projects/alice/ftp-accounts/ghost@shop.test', ['quota' => 1])
            ->assertNotFound()
            ->assertExactJson(['message' => self::notFound('ghost@shop.test')]);
        $this->deleteJson('/api/projects/alice/ftp-accounts/ghost@shop.test')
            ->assertNotFound()
            ->assertExactJson(['message' => self::notFound('ghost@shop.test')]);
    }

    public function test_the_user_a_create_took_names_the_account_for_update_and_delete(): void
    {
        $this->account('deploy@shop.test', ['unlimited_quota' => true, 'quota' => -1]);

        $this->putJson('/api/projects/alice/ftp-accounts/deploy', ['quota' => 10])
            ->assertOk()
            ->assertJsonPath('data.user', 'deploy@shop.test')
            ->assertJsonPath('data.details.quota', 10);
        $this->deleteJson('/api/projects/alice/ftp-accounts/deploy')->assertOk()->assertJsonPath('data.user', 'deploy@shop.test');

        $this->assertSame(0, FtpAccount::query()->count());
    }

    public function test_a_user_two_accounts_share_does_not_pick_one_of_them(): void
    {
        $this->account('deploy@shop.test');
        $this->account('deploy@blog.test');

        $this->deleteJson('/api/projects/alice/ftp-accounts/deploy')
            ->assertNotFound()
            ->assertExactJson(['message' => self::notFound('deploy')]);

        $this->assertSame(2, FtpAccount::query()->count());
        $this->assertSame([], $this->broker->requests());
    }

    private static function notFound(string $name): string
    {
        return "FTP account '{$name}' not found. An account is addressed as <user>@<domain>, "
            .'or by <user> alone while only one of the project\'s accounts has it.';
    }

    /** @param array<string, mixed> $details */
    private function account(string $login, array $details = ['unlimited_quota' => true, 'quota' => -1], string $directory = '/'): FtpAccount
    {
        return FtpAccount::create(['user_id' => $this->alice->id, 'user' => $login, 'directory' => $directory, 'details' => $details]);
    }
}
