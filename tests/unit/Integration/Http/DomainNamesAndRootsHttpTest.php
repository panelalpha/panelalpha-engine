<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\Domain;
use App\Models\User;
use App\System\Services\Webserver;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * Names a new domain or alias must not take, document roots that lead elsewhere through a link, redirect changes in
 * two projects at once, and domain writes that meet a project delete or a suspended project.
 */
class DomainNamesAndRootsHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const REDIRECTS_LOCK = 'domain-redirects';

    private ScriptedBroker $broker;

    private User $alice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        config(['limits.create_lock_wait_seconds' => 0]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->answer('compose.serviceContainers', json_encode(['Labels' => 'com.panelalpha.webserver=nginx-proxy']));
        $this->alice = $this->makeUser('alice', ['template' => 'dind', 'UID' => 1001, 'GID' => 1001], 'shop.test');
        $this->makeMainDomain($this->alice, 'shop.test');
    }

    protected function tearDown(): void
    {
        Cache::lock(self::REDIRECTS_LOCK)->forceRelease();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        $this->broker->uninstall();
        parent::tearDown();
    }

    /** The update route refused a self-alias; a create stored it and rendered `server_name self.test self.test`. */
    public function test_a_new_domain_that_names_itself_as_an_alias_is_refused(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'self.test', 'type' => 'addon', 'aliases' => ['self.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'self.test is the domain itself, not an alias of it.');

        $this->assertFalse(Domain::query()->where('domain', 'self.test')->exists());
    }

    /** One `www.` came off and `www.dbl.test` was stored, leaving `dbl.test` unserved and refused to every other project. */
    public function test_a_name_with_www_twice_is_refused(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'www.www.dbl.test', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'www.dbl.test still starts with www. once its www. is taken off: send the name without it.');

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
    }

    /** `www.intranet` became `intranet`, which served every request for that bare name from this project. */
    public function test_a_name_that_leaves_a_single_label_once_www_is_taken_off_is_refused(): void
    {
        $this->postJson('/api/projects/alice/domains', ['domain' => 'www.intranet', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Invalid domain name.');

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
    }

    /**
     * A main domain rename claims its new name on the project before it saves the domain row: a create of that name in
     * another project meanwhile went through, and two projects served one name.
     */
    public function test_a_name_another_projects_rename_has_claimed_is_refused(): void
    {
        $this->makeUser('bob', ['template' => 'dind', 'UID' => 1002, 'GID' => 1002], 'race.test');

        $this->postJson('/api/projects/alice/domains', ['domain' => 'race.test', 'type' => 'addon'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.domain.0', 'Domain already exists.');
        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon', 'aliases' => ['race.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Domain already exists.');
        $this->putJson('/api/projects/alice/domains/shop.test', ['aliases' => ['race.test']])
            ->assertUnprocessable()
            ->assertJsonPath('errors.aliases.0', 'Domain alias race.test is not available');

        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
    }

    /** Each project's loop check read the other's redirect before it was saved, and the two sites redirected to each other. */
    public function test_a_redirect_change_waits_for_one_running_in_another_project(): void
    {
        $running = Cache::lock(self::REDIRECTS_LOCK, 30);
        $this->assertTrue($running->get());

        try {
            $this->putJson('/api/projects/alice/domains/shop.test', ['redirect_enabled' => true, 'redirect_url' => 'https://elsewhere.test/'])
                ->assertStatus(409);
        } finally {
            $running->release();
        }

        $this->assertFalse((bool) Domain::query()->where('domain', 'shop.test')->firstOrFail()->redirectEnabled());
    }

    /** A link inside the home to /etc passed every check on the root as written, and the site served the container's /etc. */
    public function test_a_document_root_that_links_out_of_the_home_is_refused(): void
    {
        $this->broker->answer('files.existingRealPaths', exit: 77);

        $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => '/shop.test/public_html/x_etc'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document_root.0', "/shop.test/public_html/x_etc leads out of the project's home through a symbolic link, so it cannot be a document root.");

        $this->assertSame('/shop.test/public_html', Domain::query()->where('domain', 'shop.test')->firstOrFail()->getDocumentRoot());
    }

    public function test_a_document_root_that_links_into_the_engines_folder_is_refused(): void
    {
        $this->broker->answer('files.existingRealPaths', "/home/alice\n/home/alice/.panelalpha/logs\n");

        $this->putJson('/api/projects/alice/domains/shop.test', ['document_root' => '/shop.test/public_html/x_pa'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document_root.0', 'The .panelalpha folder is the engine\'s own and cannot be a document root.');
    }

    /** The project row went while the create ran, and the create answered 500 "User related to domain ... not found". */
    public function test_a_domain_created_while_the_project_is_deleted_answers_409(): void
    {
        $deleted = false;
        DB::listen(function (QueryExecuted $query) use (&$deleted): void {
            if (! $deleted && str_starts_with($query->sql, 'insert into "domains"')) {
                $deleted = true;
                DB::table('users')->where('id', $this->alice->id)->delete();
            }
        });

        $this->postJson('/api/projects/alice/domains', ['domain' => 'blog.test', 'type' => 'addon'])
            ->assertStatus(409)
            ->assertJsonPath('message', "Project 'alice' is being deleted. Wait for it to finish.");

        $this->assertTrue($deleted);
    }

    /** Every domain route refused a suspended project, but the project update renamed its main domain. */
    public function test_a_suspended_project_keeps_its_main_domain(): void
    {
        $this->alice->status = 'suspended';
        $this->alice->save();

        $this->putJson('/api/projects/alice', ['domain' => 'renamed.test'])
            ->assertStatus(409)
            ->assertJsonPath('code', 'project_suspended');

        $this->assertSame('shop.test', User::query()->whereKey($this->alice->id)->value('domain'));
        $this->assertSame(['shop.test'], Domain::query()->pluck('domain')->all());
    }
}
