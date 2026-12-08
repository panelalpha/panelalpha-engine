<?php

namespace Tests\Unit\System\Project\Backup\Manifest;

use App\Models\User;
use App\System\Project\Backup\Manifest\WordPressReader;
use App\System\Project\PhpHosting\WordPress\WordPress;
use App\System\Project\PhpHosting\WordPress\WordPressNotFound;
use Mockery;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeWordPressSite;

/** The reader waits only for a WordPress that cannot say yet whether it is installed, and no longer than its bound. */
class WordPressReaderTest extends TestCase
{
    private const array DATABASE_DOWN = ['exit_code' => 1, 'stdout' => '', 'stderr' => 'Error: Error establishing a database connection.'];

    private const int CONTAINER_ATTEMPTS = 24;

    private int $pauses = 0;

    private FakeWordPressSite $site;

    protected function setUp(): void
    {
        parent::setUp();
        $this->site = new FakeWordPressSite([], ['home' => 'https://shop.example']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_an_installed_wordpress_is_told_at_once(): void
    {
        $this->assertTrue($this->reader()->isInstalled($this->container()));
        $this->assertSame(0, $this->pauses);
        $this->assertCount(1, $this->site->calls);
    }

    public function test_a_wordpress_that_was_never_installed_is_told_at_once(): void
    {
        $this->site->installed = false;

        $this->assertFalse($this->reader()->isInstalled($this->container()));
        $this->assertSame(0, $this->pauses);
        $this->assertCount(1, $this->site->calls);
    }

    public function test_containers_without_wordpress_are_told_at_once(): void
    {
        $this->site->installed = new WordPressNotFound('No WordPress install was found in this project\'s containers.');

        $this->assertFalse($this->reader()->isInstalled($this->container()));
        $this->assertSame(0, $this->pauses);
    }

    public function test_a_container_wordpress_is_asked_again_while_it_does_not_answer(): void
    {
        $this->site->installedFirst = [new \RuntimeException('The application is not running.'), self::DATABASE_DOWN, self::DATABASE_DOWN];

        $this->assertTrue($this->reader()->isInstalled($this->container()));
        $this->assertSame(3, $this->pauses);
    }

    public function test_a_container_wordpress_found_not_installed_after_a_wait_ends_the_wait(): void
    {
        $this->site->installedFirst = [self::DATABASE_DOWN];
        $this->site->installed = false;

        $this->assertFalse($this->reader()->isInstalled($this->container()));
        $this->assertSame(1, $this->pauses);
    }

    public function test_the_wait_for_a_container_wordpress_is_bounded(): void
    {
        $this->site->installed = self::DATABASE_DOWN;

        try {
            $this->reader()->isInstalled($this->container());
            $this->fail('A WordPress that never answers is not taken for either.');
        } catch (\RuntimeException $e) {
            $this->assertSame('WordPress did not answer whether it is installed: Error: Error establishing a database connection.', $e->getMessage());
        }

        $this->assertCount(self::CONTAINER_ATTEMPTS, $this->site->calls);
        $this->assertSame(self::CONTAINER_ATTEMPTS - 1, $this->pauses);
    }

    public function test_a_php_hosting_wordpress_that_does_not_answer_is_not_waited_for(): void
    {
        $this->site->installed = self::DATABASE_DOWN;

        try {
            $this->reader()->isInstalled(new User);
            $this->fail('A WordPress that does not answer is not taken for either.');
        } catch (\RuntimeException) {
            $this->assertCount(1, $this->site->calls);
            $this->assertSame(0, $this->pauses);
        }
    }

    public function test_an_option_is_read_once(): void
    {
        $this->assertSame('https://shop.example', $this->reader()->option($this->container(), 'home'));
        $this->assertCount(1, $this->site->calls);
    }

    public function test_an_option_that_cannot_be_read_fails_without_a_wait(): void
    {
        $this->expectException(\RuntimeException::class);

        try {
            $this->reader()->option($this->container(), 'siteurl');
        } finally {
            $this->assertSame(0, $this->pauses);
            $this->assertCount(1, $this->site->calls);
        }
    }

    private function reader(): WordPressReader
    {
        return new class($this->site, function (): void {
            $this->pauses++;
        }) extends WordPressReader
        {
            public function __construct(private readonly FakeWordPressSite $site, private readonly \Closure $paused) {}

            protected function wordPress(User $user): WordPress
            {
                return $this->site->wordPress();
            }

            protected function pause(): void
            {
                ($this->paused)();
            }
        };
    }

    private function container(): User
    {
        $user = new User;
        $user->details = ['template' => 'dind'];

        return $user;
    }
}
