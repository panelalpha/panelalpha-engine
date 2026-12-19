<?php

namespace Tests\Integration\Project;

use App\Lib\Domains\CopyDomain;
use App\Models\Domain;
use App\Models\User;
use App\System\Projects;
use ReflectionMethod;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A copy got a fresh main domain only: the main domain's redirect was lost though it could be kept, and the addon
 * domains and aliases it cannot keep (they are the source's names) were dropped without a word.
 */
class CopyKeepsRedirectNamesLeftOutTest extends TestCase
{
    use InMemoryDatabase;

    private User $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->source = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_'], 'shop.example.test');
        $main = $this->makeMainDomain($this->source, 'shop.example.test');
        $main->setDetails(['aliases' => ['www.shop.example.test', 'al.test']]);
        $main->setRedirectUrl('https://example.com/');
        $main->save();
    }

    public function test_a_staging_copy_and_a_clone_keep_the_main_domains_redirect(): void
    {
        $staging = $this->source->makePendingStaging('shopstage', CopyDomain::forStaging($this->source->domain, null));
        $clone = $this->source->makeClone('shopcopy', CopyDomain::forClone($this->source->domain, null));

        foreach ([$staging, $clone] as $copy) {
            $main = $copy->refresh()->getMainDomain();
            $this->assertTrue($main?->redirectEnabled(), $copy->username);
            $this->assertSame('https://example.com/', $main?->getRedirectUrl(), $copy->username);
            $this->assertNotContains('al.test', $main?->getAliases() ?? [], $copy->username);
        }
    }

    public function test_a_copy_of_a_source_without_a_redirect_has_none(): void
    {
        $main = $this->source->getMainDomain();
        $main?->disableRedirect();
        $main?->save();

        $clone = $this->source->makeClone('shopcopy', CopyDomain::forClone($this->source->domain, null));

        $this->assertFalse($clone->refresh()->getMainDomain()?->redirectEnabled());
        $this->assertNull($clone->getMainDomain()?->getRedirectUrl());
    }

    public function test_the_domains_and_aliases_a_copy_leaves_out_are_named(): void
    {
        $this->domain('e.test', 'addon');
        $this->domain('blog.shop.example.test', 'sub');

        $this->assertSame(
            ["The source's domains e.test, blog.shop.example.test and aliases al.test were not copied: a name belongs to "
                .'one project. Add names of its own to the copy if it needs them.'],
            $this->namesNotCopied($this->source),
        );
    }

    public function test_a_source_with_only_its_main_domain_and_www_gets_no_warning(): void
    {
        $main = $this->source->getMainDomain();
        $main?->setDetails(['aliases' => ['www.shop.example.test']]);
        $main?->save();

        $this->assertSame([], $this->namesNotCopied($this->source));
    }

    private function domain(string $name, string $type): void
    {
        Domain::make([
            'user_id' => $this->source->id,
            'domain' => $name,
            'type' => $type,
            'details' => ['document_root' => "/{$name}/public_html"],
        ])->save();
    }

    /** @return list<string> */
    private function namesNotCopied(User $source): array
    {
        /** @var list<string> */
        return (new ReflectionMethod(Projects::class, 'namesNotCopied'))->invoke(null, $source);
    }
}
