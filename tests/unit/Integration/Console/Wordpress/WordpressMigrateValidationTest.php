<?php

namespace Tests\Integration\Console\Wordpress;

use App\Http\Requests\WordpressMigrationStoreRequest;
use App\Models\WordpressMigration;
use Illuminate\Support\Facades\Queue;
use Tests\Integration\WordpressMigration\ImportTargetTestCase;
use Tests\Support\TestNetwork;

/** `wordpress:migrate` prints every validation error of its input and stores no migration. */
class WordpressMigrateValidationTest extends ImportTargetTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        putenv('WORDPRESS_MIGRATE_PASSWORD=secret');
        $this->app->instance(
            WordpressMigrationStoreRequest::SOURCE_RESOLVER,
            static fn (string $host): array => [TestNetwork::routable(34)],
        );
    }

    protected function tearDown(): void
    {
        putenv('WORDPRESS_MIGRATE_PASSWORD');
        parent::tearDown();
    }

    public function test_a_malformed_url_and_source_ip_are_both_reported(): void
    {
        $this->artisan('wordpress:migrate', ['url' => 'not a url', 'username' => 'admin', '--source-ip' => 'nope'])
            ->expectsOutput('Source WordPress URL must use http or https')
            ->expectsOutput('The source ip must be a valid IP address.')
            ->assertFailed();

        $this->assertSame(0, WordpressMigration::query()->count());
    }

    public function test_the_wp_admin_password_is_required(): void
    {
        putenv('WORDPRESS_MIGRATE_PASSWORD');

        $this->artisan('wordpress:migrate', ['url' => 'https://example.com', 'username' => 'admin', '--no-interaction' => true])
            ->expectsOutput('Password required: set WORDPRESS_MIGRATE_PASSWORD or run interactively.')
            ->assertFailed();

        $this->assertSame(0, WordpressMigration::query()->count());
    }
}
