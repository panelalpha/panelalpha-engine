<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Models\User;
use App\System\Project\SiteIpAccess;
use App\System\Services\Webserver;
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

    public function test_deny_rules_come_first_and_an_allow_list_ends_with_deny_all(): void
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

    public function test_the_rules_stay_out_of_the_project_details(): void
    {
        SiteIpAccess::add($this->shop, 'deny', TestNetwork::public3(1));

        $this->getJson('/api/projects/shop')
            ->assertOk()
            ->assertJsonMissingPath('data.details.'.SiteIpAccess::DETAIL);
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
