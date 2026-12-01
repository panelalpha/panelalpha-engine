<?php

namespace Tests\Integration\Backup;

use App\Exceptions\NotFoundException;
use App\Lib\Backup\Template\TemplateFill;
use App\Lib\Backup\Template\TemplateLibrary;
use App\Lib\Deploy\DeployLog\DeployLogPaths;
use App\Lib\Project\ProjectRebuild;
use App\Lib\Project\Restore\TemplateSource;
use App\Models\Backup as BackupRecord;
use App\Models\BackupContainer;
use App\Models\User;
use App\System;
use App\System\Project\EmptyTarget;
use App\System\Services\Mysql;
use Illuminate\Support\Facades\Artisan;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\InMemoryDatabase;
use Tests\Support\LocalRoot;
use Tests\Support\RecordingMysql;
use Tests\Support\TemplateManifestFixture;
use Tests\TestCase;

/** pae backup:template:list, :show, :delete, :restore-into and :fill against a store held in memory. */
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

    public function test_fill_needs_the_project_a_wordpress_administrator_and_a_template_of_its_kind(): void
    {
        $this->storeTemplate('wp', TemplateManifestFixture::wordPress());
        $this->storeTemplate('app', TemplateManifestFixture::container());
        $blog = $this->makeUser('blog', ['mysql_prefix' => 'blog_']);

        $this->artisan('backup:template:fill wp --force')->expectsOutputToContain('Pass the project to fill with --into.')->assertExitCode(1);
        $this->artisan('backup:template:fill wp --into=nobody --force')->expectsOutputToContain("Project 'nobody' not found.")->assertExitCode(1);
        $this->artisan('backup:template:fill none --into=blog --force')->expectsOutputToContain("No template named 'none' in this store.")->assertExitCode(1);
        $this->artisan('backup:template:fill wp --into=blog --force')
            ->expectsOutputToContain("Template 'wp' is a WordPress: pass --admin-user and --admin-email.")
            ->assertExitCode(1);
        $this->artisan('backup:template:fill app --into=blog --force')
            ->expectsOutputToContain("Template 'app' is a container project and 'blog' is a php_hosting one")
            ->assertExitCode(1);
        $this->assertNull($blog->refresh()->getDetails()['source'] ?? null);
    }

    public function test_fill_puts_the_template_into_an_empty_project_of_its_kind_and_refuses_a_used_one(): void
    {
        $this->storeTemplate('app', TemplateManifestFixture::container());
        $filled = $this->fillsInMemory();
        $empty = $this->makeUser('app1', ['template' => 'dind', 'mysql_prefix' => 'app1_']);
        $this->makeMainDomain($empty, $empty->domain);
        $used = $this->makeUser('ran', ['template' => 'dind', 'mysql_prefix' => 'ran_', 'deployment_status' => 'success']);
        $this->makeMainDomain($used, $used->domain);

        $this->artisan('backup:template:fill app --into=ran --force')
            ->expectsOutputToContain("Project 'ran' already runs an application.")
            ->assertExitCode(1);
        $this->artisan('backup:template:fill app --into=app1 --force')
            ->expectsOutputToContain("Project 'app1' filled from template 'app' (app1.example.test).")
            ->assertExitCode(0);

        $this->assertSame(['app1'], $filled->getArrayCopy());
        $this->assertSame('app', $empty->refresh()->getDetails()['source']['name']);
    }

    /** @return \ArrayObject<int, string> the projects a fill reached, with the host, the deploy queue and MySQL answered in memory */
    private function fillsInMemory(): \ArrayObject
    {
        $filled = new \ArrayObject;
        $this->app->instance(System::class, new class(new RecordingMysql) extends System
        {
            public function __construct(private readonly Mysql $recorded) {}

            public function mysql(): Mysql
            {
                return $this->recorded;
            }
        });
        $this->app->instance(ProjectRebuild::class, new class extends ProjectRebuild
        {
            protected function lockQueue(DeployLogPaths $paths)
            {
                return fopen('php://memory', 'r');
            }
        });
        $this->app->instance(EmptyTarget::class, new EmptyTarget(fn (): bool => true));
        $this->app->instance(TemplateFill::class, new class($filled) extends TemplateFill
        {
            /** @param  \ArrayObject<int, string>  $filled */
            public function __construct(private readonly \ArrayObject $filled) {}

            public function fill(TemplateSource $source, BackupRecord $record, User $target): void
            {
                $this->filled->append($target->username);
            }
        });

        return $filled;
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
