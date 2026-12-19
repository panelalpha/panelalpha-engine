<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\HttpAcmeChallengeStore;
use Illuminate\Support\Facades\Cache;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * /domains/{domain}/http-acme-challenges: tokens are files in the domain's challenge directory on the host, found by
 * the domain's name or an alias, and a change that leaves challenges served needs no vhost rebuild.
 */
class HttpAcmeChallengeHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const DIR = '/opt/panelalpha/shared-hosting/data/webserver/acme-challenges/shop.test';

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        $main = $this->makeMainDomain($this->makeUser('alice', ['template' => 'dind'], 'shop.test'), 'shop.test');
        $main->setDetails(['aliases' => ['www.shop.test']]);
        $main->save();
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    public function test_the_challenges_of_a_domain_are_listed_by_its_alias(): void
    {
        $this->served(['tok-a', 'tok_b', '.', 'not.a.token']);
        $this->broker->hostFile(self::DIR . '/tok-a', 'content-a');
        $this->broker->hostFile(self::DIR . '/tok_b', 'content-b');

        $this->getJson('/api/domains/WWW.shop.test/http-acme-challenges')
            ->assertOk()
            ->assertExactJson(['data' => [
                'domain' => 'shop.test',
                'challenges' => [
                    ['token' => 'tok-a', 'content' => 'content-a'],
                    ['token' => 'tok_b', 'content' => 'content-b'],
                ],
            ]]);
    }

    public function test_a_listing_skips_a_token_whose_file_went_away(): void
    {
        $this->served(['tok-a']);
        $this->broker->answer('files.isFile', exit: 1, match: self::DIR . '/tok-a');

        $this->getJson('/api/domains/shop.test/http-acme-challenges')->assertOk()->assertJsonPath('data.challenges', []);
    }

    public function test_one_challenge_is_shown_or_not_found(): void
    {
        $this->broker->hostFile(self::DIR . '/tok-a', 'content-a');
        $this->broker->answer('files.isFile', exit: 1, match: self::DIR . '/gone');

        $this->getJson('/api/domains/shop.test/http-acme-challenges/tok-a')
            ->assertOk()
            ->assertExactJson(['data' => ['domain' => 'shop.test', 'token' => 'tok-a', 'content' => 'content-a']]);
        $this->getJson('/api/domains/shop.test/http-acme-challenges/gone')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
    }

    public function test_an_unknown_domain_is_not_found_on_every_route(): void
    {
        $this->getJson('/api/domains/other.test/http-acme-challenges')->assertNotFound();
        $this->getJson('/api/domains/other.test/http-acme-challenges/tok')->assertNotFound();
        $this->postJson('/api/domains/other.test/http-acme-challenges', ['token' => 'tok', 'content' => 'x'])->assertNotFound();
        $this->deleteJson('/api/domains/other.test/http-acme-challenges')->assertNotFound();
        $this->deleteJson('/api/domains/other.test/http-acme-challenges/tok')->assertNotFound();

        $this->assertSame([], $this->broker->requests());
    }

    public function test_a_token_that_exists_already_is_a_conflict(): void
    {
        $this->postJson('/api/domains/shop.test/http-acme-challenges', ['token' => 'tok-a', 'content' => 'content-a'])
            ->assertStatus(409)
            ->assertExactJson(['message' => 'Challenge token already exists']);

        $this->assertSame(['files.isFile'], $this->broker->actions());
    }

    public function test_a_token_added_beside_another_is_written_without_a_rebuild(): void
    {
        $this->served(['tok-a']);
        $this->broker->answer('files.isFile', exit: 1, match: self::DIR . '/tok-new');

        $this->postJson('/api/domains/shop.test/http-acme-challenges', ['token' => 'tok-new', 'content' => 'new-content'])
            ->assertCreated()
            ->assertExactJson(['data' => ['domain' => 'shop.test', 'token' => 'tok-new', 'content' => 'new-content']]);

        $this->assertStringContainsString(self::DIR . '/tok-new', implode(' ', array_merge(...$this->broker->requests())));
        $this->assertNotContains('compose.nginxReload', $this->broker->actions());
    }

    /**
     * The content was checked as 512 characters and stored as 512 bytes, so multibyte content passed validation and was
     * refused by the store with a bare message.
     */
    public function test_content_over_512_bytes_is_refused_as_a_validation_error_whatever_its_characters(): void
    {
        $this->postJson('/api/domains/shop.test/http-acme-challenges', ['token' => 'tok-new', 'content' => str_repeat('é', 300)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['content'])
            ->assertJsonPath('errors.content.0', 'The content must not be greater than 512 bytes.')
            ->assertJsonPath('problems.0.field', 'content');

        $this->assertSame([], $this->broker->requests(), 'nothing was asked of the host');
    }

    public function test_content_of_512_bytes_is_taken(): void
    {
        $this->served(['tok-a']);
        $this->broker->answer('files.isFile', exit: 1, match: self::DIR . '/tok-new');

        $this->postJson('/api/domains/shop.test/http-acme-challenges', ['token' => 'tok-new', 'content' => str_repeat('é', 256)])
            ->assertCreated();
    }

    /** A change of the domain's challenges waits for the one running and refuses with 409 when it does not end in time. */
    public function test_a_change_while_another_holds_the_domain_lock_is_a_conflict(): void
    {
        config(['webserver.acme_challenge_lock_wait_seconds' => 0]);
        $this->served(['tok-a']);
        $held = Cache::lock('acme-challenges:shop.test', 10);
        $this->assertTrue($held->get());

        try {
            $this->deleteJson('/api/domains/shop.test/http-acme-challenges/tok-a')
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', HttpAcmeChallengeStore::LOCK_CODE);
            $this->deleteJson('/api/domains/www.shop.test/http-acme-challenges')
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', HttpAcmeChallengeStore::LOCK_CODE);
        } finally {
            $held->release();
        }

        $this->assertSame([], $this->broker->valuesOf('files.removeIfExists'));
        $this->assertSame([], $this->broker->valuesOf('acme.removeChallenges'));
    }

    public function test_deleting_every_challenge_of_a_domain_with_none_changes_nothing(): void
    {
        $this->served([]);

        $this->deleteJson('/api/domains/shop.test/http-acme-challenges')->assertNoContent();

        $this->assertSame([], $this->broker->valuesOf('files.removeTree'));
        $this->assertSame([], $this->broker->valuesOf('acme.removeChallenges'));
    }

    public function test_deleting_one_of_two_challenges_keeps_them_served(): void
    {
        $this->served(['tok-a', 'tok-b']);

        $this->deleteJson('/api/domains/shop.test/http-acme-challenges/tok-a')->assertNoContent();

        $this->assertSame([[self::DIR . '/tok-a']], $this->broker->valuesOf('files.removeIfExists'));
        $this->assertNotContains('compose.nginxReload', $this->broker->actions());
    }

    public function test_deleting_a_challenge_that_is_not_there_is_not_found(): void
    {
        $this->broker->answer('files.isFile', exit: 1, match: self::DIR . '/gone');

        $this->deleteJson('/api/domains/shop.test/http-acme-challenges/gone')->assertNotFound()->assertExactJson(['message' => 'Not Found']);
        $this->assertSame([], $this->broker->valuesOf('files.removeIfExists'));
    }

    /** @param list<string> $names */
    private function served(array $names): void
    {
        $this->broker->answer('files.listAllNames', implode("\n", $names) . "\n");
    }
}
