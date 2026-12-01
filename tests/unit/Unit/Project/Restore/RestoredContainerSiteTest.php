<?php

namespace Tests\Unit\Project\Restore;

use App\Lib\Project\Restore\RestoredContainerSite;
use App\Models\User;
use App\System\Project\Backup\Manifest\WordPressReader;
use App\System\Project\PhpHosting\WordPress\ContainerSiteCopy;
use Mockery;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeWordPressSite;

/** A container WordPress that came back with a backup names the addresses it was backed up on until it is pointed at its new project. */
class RestoredContainerSiteTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_a_restored_wordpress_answers_as_its_new_domain(): void
    {
        $site = $this->site('https://www.shop.example', 'https://www.shop.example');
        $site->options['about'] = 'https://shop.example/about https://www.shop.example/ https://other.example/';

        $this->restored($site)->pointAtItselfFromItsOwnAddresses($this->user(), ['shop.example']);

        $this->assertSame('https://copy.example', $site->options['home']);
        $this->assertSame('https://copy.example', $site->options['siteurl']);
        $this->assertSame('https://copy.example/about https://copy.example/ https://other.example/', $site->options['about']);
    }

    /** A backup taken after a domain change: the database names an address the project record does not. */
    public function test_the_addresses_its_database_names_are_rewritten_without_a_known_host(): void
    {
        $site = $this->site('https://old.example', 'https://old.example');

        $this->restored($site)->pointAtItselfFromItsOwnAddresses($this->user(), []);

        $this->assertSame('https://copy.example', $site->options['home']);
    }

    public function test_containers_without_wordpress_are_left_alone(): void
    {
        $site = $this->site('https://shop.example', 'https://shop.example');

        $this->restored($site, version: null)->pointAtItselfFromItsOwnAddresses($this->user(), ['shop.example']);

        $this->assertSame([], $site->calls);
    }

    public function test_a_wordpress_that_was_never_installed_is_left_alone(): void
    {
        $site = $this->site('https://shop.example', 'https://shop.example');
        $site->installed = false;

        $this->restored($site)->pointAtItselfFromItsOwnAddresses($this->user(), ['shop.example']);

        $this->assertSame([], $site->searchReplaces());
        $this->assertSame('https://shop.example', $site->options['home']);
    }

    public function test_a_site_already_on_its_own_domain_is_not_rewritten(): void
    {
        $site = $this->site('https://copy.example', 'https://copy.example');

        $this->restored($site)->pointAtItselfFromItsOwnAddresses($this->user(), ['copy.example']);

        $this->assertSame([], $site->searchReplaces());
    }

    public function test_the_hosts_a_template_names_are_rewritten_as_given(): void
    {
        $site = $this->site('https://shop.example', 'https://shop.example');

        $this->restored($site)->pointAtItself($this->user(), ['shop.example']);

        $this->assertSame('https://copy.example', $site->options['siteurl']);
    }

    private function restored(FakeWordPressSite $site, ?string $version = '6.8'): RestoredContainerSite
    {
        $reader = new class($version) extends WordPressReader
        {
            public function __construct(private readonly ?string $version) {}

            public function version(User $user): ?string
            {
                return $this->version;
            }
        };

        return new RestoredContainerSite(
            new ContainerSiteCopy(static fn (User $user) => $site->wordPress(), static fn (string $database): ?int => null),
            $reader,
            retrySeconds: 0,
        );
    }

    private function site(string $home, string $siteUrl): FakeWordPressSite
    {
        return new FakeWordPressSite(['DB_NAME' => 'wordpress'], ['home' => $home, 'siteurl' => $siteUrl]);
    }

    private function user(): User
    {
        $user = new User;
        $user->id = 7;
        $user->username = 'copy';
        $user->domain = 'copy.example';

        return $user;
    }
}
