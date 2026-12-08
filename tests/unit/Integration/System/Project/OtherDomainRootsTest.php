<?php

namespace Tests\Integration\System\Project;

use App\Models\Domain;
use App\System\Project\OtherDomainRoots;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

class OtherDomainRootsTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    public function test_it_names_the_directories_of_the_projects_other_domains(): void
    {
        $user = $this->makeUser('app', [], 'wp.test');
        $main = $this->makeMainDomain($user, 'wp.test');
        $main->setDocumentRoot('/public_html');
        $main->save();
        $this->domain($user->id, 'addon.test', 'addon', null);
        $this->domain($user->id, 'blog.wp.test', 'sub', '/blog.wp.test/public_html');
        $this->domain($user->id, 'shop.test', 'addon', '/public_html/shop');
        $this->domain($user->id, 'hidden.test', 'addon', '/.hidden/public_html');
        $this->domain($user->id, 'again.test', 'addon', '/addon.test/public_html');

        $this->assertSame(['addon.test', 'blog.wp.test'], OtherDomainRoots::entries($user));
    }

    public function test_a_project_with_its_main_domain_only_keeps_nothing(): void
    {
        $user = $this->makeUser('solo', [], 'solo.test');
        $this->makeMainDomain($user, 'solo.test');

        $this->assertSame([], OtherDomainRoots::entries($user));
    }

    private function domain(int $userId, string $name, string $type, ?string $root): void
    {
        $domain = Domain::make(['user_id' => $userId, 'domain' => $name, 'type' => $type, 'details' => $root === null ? [] : ['document_root' => $root]]);
        $domain->save();
    }
}
