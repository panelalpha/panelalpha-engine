<?php

namespace Tests\Integration\WordpressMigration;

use App\Jobs\MigrateWordpress;
use App\Models\WordpressMigration;
use Illuminate\Support\Facades\Queue;
use Tests\Support\TestNetwork;

/**
 * wordpress:migrate with no password exits non-zero and does not create a record.
 * The password is never a positional argument; the test calls the command in-process.
 */
class WordpressMigrationArtisanTest extends WordpressMigrationTestCase
{
    public function test_migrate_without_password_fails_and_creates_no_record(): void
    {
        putenv('WORDPRESS_MIGRATE_PASSWORD');
        unset($_ENV['WORDPRESS_MIGRATE_PASSWORD'], $_SERVER['WORDPRESS_MIGRATE_PASSWORD']);

        $this->artisan('wordpress:migrate', [
            'url' => 'https://example.com/blog',
            'username' => 'admin',
        ])->assertFailed();

        $this->assertSame(0, WordpressMigration::query()->count());
    }

    public function test_migrate_starts_a_wp_admin_import_with_the_password_from_the_environment(): void
    {
        Queue::fake();
        putenv('WORDPRESS_MIGRATE_PASSWORD=secret');
        try {
            $this->artisan('wordpress:migrate', [
                'url' => 'https://' . TestNetwork::routable(34) . '/blog',
                'username' => 'admin',
            ])->assertSuccessful();
        } finally {
            putenv('WORDPRESS_MIGRATE_PASSWORD');
        }

        $migration = WordpressMigration::query()->sole();
        $this->assertSame(WordpressMigration::METHOD_WP_ADMIN, $migration->method);
        $this->assertSame('admin', $migration->username);
        $this->assertSame('secret', $migration->secretsForWorker()['password']);
        $this->assertNull($migration->secretsForWorker()['source_token']);
        Queue::assertPushed(MigrateWordpress::class, 1);
    }

    public function test_migrate_has_no_method_option_any_more(): void
    {
        $this->assertFalse($this->app->make(\Illuminate\Contracts\Console\Kernel::class)->all()['wordpress:migrate']->getDefinition()->hasOption('method'));
    }
}
