<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System\Project\SiteIpAccess;
use App\System\Project\SitePasswordProtection;
use App\System\Project\SiteProtectionLock;
use App\System\Services\Webserver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TestNetwork;
use Tests\TestCase;

/**
 * The project's IP rules over the API: listed, added and removed, each change rewriting the vhosts and reloading the
 * proxy before it answers. Every broker request is answered by a recording client.
 */
class ProjectIpAccessHttpTest extends TestCase
{
    use InMemoryDatabase;

    private string $tmpRoot;

    private string $requests;

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        // The site password is stored encrypted; the password cases need a key.
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);

        $this->tmpRoot = sys_get_temp_dir().'/ip-access-'.bin2hex(random_bytes(4));
        mkdir($this->tmpRoot, 0755, true);
        $this->requests = $this->tmpRoot.'/requests.log';
        $this->answerBrokerWith('nginx-proxy');

        $this->shop = $this->makeUser('shop');
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, null);
        File::deleteDirectory($this->tmpRoot);
        parent::tearDown();
    }

    public function test_a_project_without_rules_lists_none(): void
    {
        $this->getJson('/api/projects/shop/ip-access')
            ->assertOk()
            ->assertExactJson(['data' => ['rules' => [], 'enforced' => true]]);
    }

    public function test_a_note_with_a_nul_is_refused_by_name_not_stored_cut_at_it(): void
    {
        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'allow', 'address' => TestNetwork::public(77), 'note' => "n\0"])
            ->assertStatus(422)
            ->assertJsonPath('errors.note.0', 'The note field cannot contain a NUL byte.');

        $this->assertSame([], SiteIpAccess::rules($this->shop->fresh()));
    }

    public function test_a_rule_is_added_in_canonical_form_and_applied_before_the_answer(): void
    {
        $response = $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'allow', 'address' => TestNetwork::public(77).'/24', 'note' => ' office '])
            ->assertCreated()
            ->assertJsonPath('data.action', 'allow')
            ->assertJsonPath('data.address', TestNetwork::prefix(TestNetwork::public(77), 24))
            ->assertJsonPath('data.note', 'office');

        $id = (string) $response->json('data.id');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $id);
        $this->assertNotSame('', (string) $response->json('data.created_at'));
        $this->assertContains('compose.nginxReload', $this->askedActions());

        $this->getJson('/api/projects/shop/ip-access')
            ->assertOk()
            ->assertJsonPath('data.rules.0.id', $id)
            ->assertJsonPath('data.rules.0.address', TestNetwork::prefix(TestNetwork::public(77), 24))
            ->assertJsonPath('data.enforced', true);
    }

    public function test_the_narrower_rule_comes_first_and_an_allow_list_ends_with_deny_all(): void
    {
        $range = TestNetwork::prefix(TestNetwork::public2(9), 24);
        SiteIpAccess::add($this->shop, 'allow', $range);
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::public2(9));
        SiteIpAccess::add($this->shop, 'allow', '2001:db8::/32');

        $this->assertSame([
            'deny '.TestNetwork::public2(9).';',
            "allow {$range};",
            'allow 2001:db8::/32;',
            'deny all;',
        ], SiteIpAccess::directives($this->shop->refresh()));
    }

    /** nginx takes the first match: a deny of every address added before an allow of one must not shut that one out. */
    public function test_an_allow_added_after_a_deny_of_every_address_still_lets_its_address_in(): void
    {
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::ANY_CIDR);
        SiteIpAccess::add($this->shop, 'allow', TestNetwork::public2(9));
        SiteIpAccess::add($this->shop, 'allow', TestNetwork::prefix(TestNetwork::public3(1), 24));
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::prefix(TestNetwork::public3(1), 24));

        $this->assertSame([
            'allow '.TestNetwork::public2(9).';',
            'deny '.TestNetwork::prefix(TestNetwork::public3(1), 24).';',
            'allow '.TestNetwork::prefix(TestNetwork::public3(1), 24).';',
            'deny '.TestNetwork::ANY_CIDR.';',
            'deny all;',
        ], SiteIpAccess::directives($this->shop->refresh()));
    }

    public function test_deny_rules_alone_let_everyone_else_in(): void
    {
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::public2(9));

        $this->assertSame(['deny '.TestNetwork::public2(9).';'], SiteIpAccess::directives($this->shop->refresh()));
        $this->assertSame(['ip_access_enabled' => false, 'ip_access_directives' => []], SiteIpAccess::nginxTemplateVars($this->makeUser('open')));
    }

    public function test_invalid_duplicate_and_one_too_many_rules_are_refused_on_their_field(): void
    {
        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'block', 'address' => TestNetwork::private(1)])
            ->assertStatus(422)->assertJsonValidationErrors('action');
        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny', 'address' => 'example.com'])
            ->assertStatus(422)->assertJsonValidationErrors('address');
        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny'])
            ->assertStatus(422)->assertJsonValidationErrors('address');

        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny', 'address' => TestNetwork::private(1)])->assertCreated();
        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny', 'address' => TestNetwork::private(1).'/32'])
            ->assertStatus(422)->assertJsonValidationErrors('address');
        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'allow', 'address' => TestNetwork::private(1)])->assertCreated();

        $rules = SiteIpAccess::rules($this->shop->refresh());
        for ($i = count($rules); $i < SiteIpAccess::MAX_RULES; $i++) {
            $rules[] = ['id' => sprintf('%016x', $i), 'action' => 'deny', 'address' => TestNetwork::add(TestNetwork::private2(1), $i), 'note' => null, 'created_at' => ''];
        }
        $this->shop->setDetails([SiteIpAccess::DETAIL => $rules]);
        $this->shop->save();

        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny', 'address' => TestNetwork::public3(1)])
            ->assertStatus(422)->assertJsonValidationErrors('address');
    }

    public function test_a_rule_is_removed_and_an_unknown_one_is_404(): void
    {
        $rule = SiteIpAccess::add($this->shop, 'deny', TestNetwork::public3(1));
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::public3(2));

        $this->deleteJson('/api/projects/shop/ip-access/rules/'.$rule['id'])->assertOk()->assertExactJson(['success' => true]);
        $this->deleteJson('/api/projects/shop/ip-access/rules/'.$rule['id'])->assertNotFound();
        $this->assertSame([TestNetwork::public3(2)], array_column(SiteIpAccess::rules($this->shop->refresh()), 'address'));
    }

    public function test_removing_the_last_rule_forgets_the_detail(): void
    {
        $rule = SiteIpAccess::add($this->shop, 'deny', TestNetwork::public3(1));

        $this->deleteJson('/api/projects/shop/ip-access/rules/'.$rule['id'])->assertOk();

        $this->assertArrayNotHasKey(SiteIpAccess::DETAIL, $this->shop->refresh()->getDetails());
    }

    public function test_an_unknown_project_is_404(): void
    {
        $this->getJson('/api/projects/nobody/ip-access')->assertNotFound();
        $this->postJson('/api/projects/nobody/ip-access/rules', ['action' => 'deny', 'address' => TestNetwork::private(1)])->assertNotFound();
        $this->deleteJson('/api/projects/nobody/ip-access/rules/abc')->assertNotFound();
    }

    public function test_another_webserver_does_not_enforce_a_classic_project(): void
    {
        $this->answerBrokerWith('apache');
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, 'apache');
        (new \ReflectionProperty(Webserver::class, 'edge'))->setValue(null, false);

        $this->getJson('/api/projects/shop/ip-access')->assertOk()->assertJsonPath('data.enforced', false);

        (new \ReflectionProperty(Webserver::class, 'edge'))->setValue(null, null);
    }

    public function test_a_rule_the_webserver_would_not_apply_is_refused_and_not_stored(): void
    {
        $this->answerBrokerWith('apache');
        (new \ReflectionProperty(Webserver::class, 'currentWebserver'))->setValue(null, 'apache');
        (new \ReflectionProperty(Webserver::class, 'edge'))->setValue(null, true);

        $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny', 'address' => TestNetwork::private(1)])
            ->assertStatus(409)
            ->assertJsonPath('problems.0.code', 'ip_access_not_enforced');

        (new \ReflectionProperty(Webserver::class, 'edge'))->setValue(null, null);
        $this->getJson('/api/projects/shop/ip-access')->assertOk()->assertJsonPath('data.rules', []);
    }

    public function test_the_rules_stay_out_of_the_project_details(): void
    {
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::public3(1));

        $this->getJson('/api/projects/shop')
            ->assertOk()
            ->assertJsonMissingPath('data.details.'.SiteIpAccess::DETAIL);
    }

    /**
     * Parallel adds each read the list, append and write it back, so none may lose another's rule. Two workers that
     * loaded the project before either wrote are the same race, one after the other.
     */
    public function test_a_change_reads_the_rules_the_change_before_it_stored(): void
    {
        $first = User::findByUsername('shop');
        $second = User::findByUsername('shop');
        $this->assertNotNull($first);
        $this->assertNotNull($second);

        SiteIpAccess::add($first, 'deny', TestNetwork::public2(1));
        SiteIpAccess::add($second, 'deny', TestNetwork::public2(2));
        $this->assertSame(
            [TestNetwork::public2(1), TestNetwork::public2(2)],
            array_column(SiteIpAccess::rules($this->shop->refresh()), 'address'),
        );

        $removed = SiteIpAccess::rules($this->shop)[0]['id'];
        $this->assertTrue(SiteIpAccess::remove($first, $removed));
        SiteIpAccess::add($second, 'deny', TestNetwork::public2(3));
        $this->assertSame(
            [TestNetwork::public2(2), TestNetwork::public2(3)],
            array_column(SiteIpAccess::rules($this->shop->refresh()), 'address'),
            'a stale list put the removed rule back',
        );
    }

    public function test_a_change_that_cannot_get_its_turn_is_refused_and_stores_nothing(): void
    {
        config(['site_protection.lock_wait_seconds' => 0]);
        $held = Cache::lock(SiteIpAccess::lockKey($this->shop), 60);
        $this->assertTrue($held->get());

        try {
            $this->postJson('/api/projects/shop/ip-access/rules', ['action' => 'deny', 'address' => TestNetwork::public2(4)])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'ip_access_busy');
            $this->deleteJson('/api/projects/shop/ip-access/rules/0000000000000000')
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'ip_access_busy');
        } finally {
            $held->forceRelease();
        }

        $this->assertSame([], SiteIpAccess::rules($this->shop->refresh()));
    }

    /**
     * Adds queue behind each other's vhost rebuild, and the panel waits 30 seconds for an Engine call. A change waits
     * only as long as still lets it answer inside that budget, and is refused untouched otherwise.
     */
    public function test_a_queued_change_gives_up_before_its_caller_does(): void
    {
        $this->assertLessThanOrEqual(15, SiteProtectionLock::WAIT_SECONDS);
        $this->assertSame(SiteProtectionLock::key($this->shop), SiteIpAccess::lockKey($this->shop));
    }

    /**
     * A removal sent beside a set loaded the project without a password, returned without touching it and answered
     * 200; the password the set stored stayed on. It reads the stored state, so the removal sticks.
     */
    public function test_a_password_removal_acts_on_the_stored_password(): void
    {
        $removalCall = User::findByUsername('shop');
        $this->assertNotNull($removalCall);

        SitePasswordProtection::set($this->shop, 'race-pw');
        SitePasswordProtection::unset($removalCall);

        $this->assertFalse(SitePasswordProtection::isEnabled($this->shop->refresh()));
    }

    public function test_a_password_change_that_cannot_get_its_turn_is_refused_and_stores_nothing(): void
    {
        config(['site_protection.lock_wait_seconds' => 0]);
        $held = Cache::lock(SiteIpAccess::lockKey($this->shop), 60);
        $this->assertTrue($held->get());

        try {
            $this->putJson('/api/projects/shop/password', ['password' => 'race-pw'])
                ->assertStatus(409)
                ->assertJsonPath('problems.0.code', 'site_password_busy');
        } finally {
            $held->forceRelease();
        }

        $this->assertFalse(SitePasswordProtection::isEnabled($this->shop->refresh()));
    }

    /** @return list<string> */
    private function askedActions(): array
    {
        if (! is_file($this->requests)) {
            return [];
        }
        $actions = [];
        foreach (file($this->requests, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $action = LocalRoot::action(explode(' ', $line));
            if ($action !== null) {
                $actions[] = $action;
            }
        }

        return $actions;
    }

    private function answerBrokerWith(string $webserver): void
    {
        $client = $this->tmpRoot.'/pa-root';
        $labels = json_encode(['Labels' => "com.panelalpha.webserver={$webserver}"]);
        file_put_contents($client, implode("\n", [
            '#!/bin/sh',
            'echo "$0 $*" >> '.escapeshellarg($this->requests),
            'case "$*" in *compose.serviceContainers*) echo '.escapeshellarg((string) $labels).' ;; esac',
            'exit 0',
            '',
        ]));
        chmod($client, 0755);
        LocalRoot::answerWith($client);
    }
}
