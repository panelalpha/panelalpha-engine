<?php

namespace Tests\Integration\Backup;

use App\Exceptions\NotFoundException;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Models\BackupContainer;
use Illuminate\Support\Facades\Artisan;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\TemplateManifestFixture;
use Tests\TestCase;

/** pae backup:template:list, :show, :delete and :restore-into against a store held in memory. */
class TemplateCommandsTest extends TestCase
{
    use InMemoryDatabase;

    private FakeStorage $store;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
        $this->bootInMemoryDatabase();
        LocalRoot::answerLocally();
        $this->store = new FakeStorage;
        $this->app->instance(TemplateLibrary::class, new TemplateLibrary(fn (): FakeStorage => $this->store));
        BackupContainer::query()->create(['name' => 'shared', 'driver' => 'local', 'location' => '/srv/backups', 'credentials' => null])->makeDefault();
    }

    protected function tearDown(): void
    {
        LocalRoot::answerByBroker();
        parent::tearDown();
    }

    public function test_list_and_show_read_the_store(): void
    {
        $this->artisan('backup:template:list')->expectsOutputToContain('No templates in this store.')->assertExitCode(0);
        $this->storeTemplate('wp', TemplateManifestFixture::wordPress());
        $this->store->objects['templates/half/home.tar.gz'] = 'x';

        $this->assertSame(0, Artisan::call('backup:template:list', ['--json' => true]));
        $this->assertSame(['half', 'wp'], array_column(json_decode(Artisan::output(), true), 'name'));
        $this->artisan('backup:template:show wp --container=shared')
            ->expectsOutputToContain('From:        shop (php_hosting)')
            ->expectsOutputToContain('WordPress:   6.8.1')
            ->expectsOutputToContain('WooCommerce: 9.4.2')
            ->expectsOutputToContain('Missing:     none')
            ->assertExitCode(0);
        $this->artisan('backup:template:show half')->expectsOutputToContain("No template named 'half' in this store.")->assertExitCode(1);
    }

    public function test_delete_removes_the_folder_and_a_name_that_holds_nothing_fails(): void
    {
        $this->storeTemplate('wp', TemplateManifestFixture::wordPress());

        $this->artisan('backup:template:delete wp --force')->expectsOutputToContain("Template 'wp' deleted.")->assertExitCode(0);
        $this->assertSame([], $this->store->objects);
        $this->artisan('backup:template:delete wp --force')->expectsOutputToContain("No template named 'wp' in this store.")->assertExitCode(1);
    }

    public function test_a_store_that_is_not_there_is_named(): void
    {
        $this->expectException(NotFoundException::class);
        $this->expectExceptionMessage("Backup container 'nowhere' not found.");

        Artisan::call('backup:template:list', ['--container' => 'nowhere']);
    }

    public function test_restore_into_needs_the_new_name_and_a_wordpress_administrator(): void
    {
        $this->storeTemplate('wp', TemplateManifestFixture::wordPress());

        $this->artisan('backup:template:restore-into wp --force')->expectsOutputToContain('Pass the new project name with --as.')->assertExitCode(1);
        $this->artisan('backup:template:restore-into wp --as=blog --force')
            ->expectsOutputToContain("Template 'wp' is a WordPress: pass --admin-user and --admin-email.")
            ->assertExitCode(1);
    }

    /** @param  array<string, mixed>  $document */
    private function storeTemplate(string $name, array $document): void
    {
        foreach ($document['items'] as $item) {
            if ($item['type'] !== 'manifest') {
                $this->store->objects["templates/{$name}/{$item['file']}"] = str_repeat('x', $item['size_bytes']);
            }
        }
        $this->store->objects["templates/{$name}/manifest.json"] = TemplateManifestFixture::json($document);
    }
}
