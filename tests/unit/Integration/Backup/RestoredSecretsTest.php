<?php

namespace Tests\Integration\Backup;

use App\Lib\Backup\Stored\ProjectBackupLocation;
use App\Lib\Backup\Stored\StoredBackup;
use App\Lib\Backup\Stored\StoredBackups;
use App\Lib\Backup\Stored\StoredManifest;
use App\Lib\Project\Restore\LiveProjectSource;
use App\Lib\Project\Restore\TemplateSource;
use App\Models\BackupContainer;
use App\System;
use App\System\Project\Dind\Strategy\AccountSecrets;
use Tests\Integration\System\Project\Backup\FakeStorage;
use Tests\Support\FixedManifestKeys;
use Tests\Support\InMemoryDatabase;
use Tests\Support\StoredManifestFixture;
use Tests\TestCase;

/**
 * A project restored from a backup, or an empty one filled from it, takes the backed-up project's salt, so under its
 * name it derives the secrets that project had; a project made from a template keeps the salt of its own it was created
 * with.
 */
class RestoredSecretsTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->app->forgetInstance('encrypter');
    }

    public function test_a_project_restored_from_a_stored_backup_takes_its_salt(): void
    {
        $salt = AccountSecrets::newProjectDetails();

        $restored = $this->templateSource(StoredManifestFixture::backup(['environment' => $salt]))->secretsDetails('shop');

        $this->assertSame($salt, $restored);
        $this->assertSame(
            AccountSecrets::ofAccount('shop', $salt, AccountSecrets::INSTANCE_SECRET),
            AccountSecrets::ofAccount('shop', $restored, AccountSecrets::INSTANCE_SECRET),
        );
    }

    public function test_a_stored_backup_taken_before_salts_gives_the_old_values_under_its_name(): void
    {
        $restored = $this->templateSource(StoredManifestFixture::backup())->secretsDetails('shop');

        $this->assertSame([AccountSecrets::SALT_DETAIL => null], $restored);
        $this->assertSame(
            hash_hmac('sha256', AccountSecrets::INSTANCE_SECRET.':shop', (string) config('app.key')),
            AccountSecrets::ofAccount('shop', $restored, AccountSecrets::INSTANCE_SECRET),
        );
    }

    public function test_a_project_made_from_a_template_keeps_its_own_salt(): void
    {
        $source = $this->templateSource(StoredManifestFixture::container(['environment' => AccountSecrets::newProjectDetails()]));

        $this->assertSame([], $source->secretsDetails('shop'));
        $this->assertSame([], $this->templateSource(StoredManifestFixture::container())->secretsDetails('shop'));
    }

    public function test_a_restore_of_a_live_projects_backup_takes_the_salt_its_manifest_recorded(): void
    {
        $salt = AccountSecrets::newProjectDetails();
        $shop = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_', ...AccountSecrets::newProjectDetails()], 'shop.example.test');
        $manifest = StoredManifest::parse(StoredManifestFixture::json(StoredManifestFixture::backup(['environment' => $salt])));

        $this->assertSame($salt, (new LiveProjectSource(new System, $shop, $manifest))->secretsDetails('shop2'));
    }

    public function test_a_restore_without_a_manifest_takes_the_projects_salt_as_it_is_now(): void
    {
        $salt = AccountSecrets::newProjectDetails();
        $shop = $this->makeUser('shop', ['template' => 'dind', 'mysql_prefix' => 'shop_', ...$salt], 'shop.example.test');

        $this->assertSame($salt, (new LiveProjectSource(new System, $shop))->secretsDetails('shop2'));
    }

    public function test_the_new_project_of_a_restore_takes_its_secrets_details_before_it_is_saved(): void
    {
        $source = (string) file_get_contents(app_path('Lib/Project/ProjectRestore.php'));
        $create = substr($source, (int) strpos($source, 'public function createTarget('));
        $create = substr($create, 0, (int) strpos($create, "\n    }\n"));

        $this->assertMatchesRegularExpression('/\$target->setDetails\(\$source->secretsDetails\(\(string\) \$target->username\)\);(.|\R)*\$target->save\(\);/', $create);
    }

    public function test_a_project_filled_from_a_backup_takes_its_secrets_details_before_anything_is_made_for_it(): void
    {
        $source = (string) file_get_contents(app_path('Lib/Backup/Template/TemplateFill.php'));
        $fill = substr($source, (int) strpos($source, 'private function restoreInto('));
        $fill = substr($fill, 0, (int) strpos($fill, "\n    }\n"));

        $this->assertMatchesRegularExpression(
            '/\$target->setDetails\(\$source->secretsDetails\(\(string\) \$target->username\)\);\R\s*\$target->save\(\);(.|\R)*\$restored->create\((.|\R)*\$source->restoreBackupInto\(/',
            $fill,
        );
    }

    /** @param  array<string, mixed>  $document */
    private function templateSource(array $document): TemplateSource
    {
        $container = new BackupContainer;
        $container->id = 7;
        $container->credentials = ['prefix' => 'engines'];
        $manifest = StoredManifest::parse(StoredManifestFixture::json($document));
        $stored = new StoredBackup(new ProjectBackupLocation($container, $manifest->username(), (int) $manifest->backupId()), $manifest, []);

        return new TemplateSource(new System, new StoredBackups(fn (): FakeStorage => new FakeStorage, new FixedManifestKeys), $stored);
    }
}
