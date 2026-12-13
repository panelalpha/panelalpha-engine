<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Lib\Backup\ArchivePriority;
use App\Lib\Backup\KeptBackupRetention;
use App\Models\Setting;
use Tests\TestCase;

/**
 * `GET`/`PUT /system/backup-settings` read and write the engine's settings,
 * which is what the archive commands read when they start.
 */
class BackupSettingsHttpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(Authenticate::class);
        Setting::setRuntimeSettings([
            ArchivePriority::SETTING_NICE => null,
            ArchivePriority::SETTING_IONICE_CLASS => null,
            KeptBackupRetention::setting()->name() => null,
        ]);
    }

    protected function tearDown(): void
    {
        Setting::clearRuntimeSettings();
        parent::tearDown();
    }

    public function test_a_fresh_engine_runs_its_archives_at_its_own_priority(): void
    {
        $response = $this->getJson('/api/system/backup-settings');

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertNull($response->json('data.nice'));
        $this->assertNull($response->json('data.ionice_class'));
    }

    public function test_setting_the_two_values_stores_them_where_the_archives_read_them(): void
    {
        $response = $this->putJson('/api/system/backup-settings', ['nice' => 10, 'ionice_class' => 3]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(10, $response->json('data.nice'));
        $this->assertSame(3, $response->json('data.ionice_class'));
        $this->assertSame(['nice', '-n', '10', 'ionice', '-c', '3'], ArchivePriority::configured()->prefix());
    }

    public function test_what_was_written_is_what_is_read_back(): void
    {
        $this->putJson('/api/system/backup-settings', ['nice' => 15, 'ionice_class' => 2]);

        $response = $this->getJson('/api/system/backup-settings');

        $this->assertSame(['nice' => 15, 'ionice_class' => 2, 'deleted_project_backup_days' => 30], $response->json('data'));
    }

    public function test_a_field_left_out_is_left_as_it_was(): void
    {
        $this->putJson('/api/system/backup-settings', ['nice' => 10, 'ionice_class' => 3]);

        $response = $this->putJson('/api/system/backup-settings', ['nice' => 5]);

        $this->assertSame(['nice' => 5, 'ionice_class' => 3, 'deleted_project_backup_days' => 30], $response->json('data'));
    }

    public function test_a_null_switches_that_half_off_again(): void
    {
        $this->putJson('/api/system/backup-settings', ['nice' => 10, 'ionice_class' => 3]);

        $response = $this->putJson('/api/system/backup-settings', ['nice' => null]);

        $this->assertNull($response->json('data.nice'));
        $this->assertSame(3, $response->json('data.ionice_class'));
        $this->assertNull(Setting::get(ArchivePriority::SETTING_NICE));
    }

    public function test_a_value_out_of_range_is_refused(): void
    {
        foreach ([['nice' => 20], ['nice' => -1], ['ionice_class' => 1], ['ionice_class' => 4]] as $body) {
            $response = $this->putJson('/api/system/backup-settings', $body);

            $this->assertSame(422, $response->getStatusCode(), json_encode($body).' was accepted');
        }
        $this->assertSame([], ArchivePriority::configured()->prefix());
    }

    /** `true` passes Laravel's integer rule as 1. */
    public function test_a_boolean_is_refused_and_changes_nothing(): void
    {
        $this->putJson('/api/system/backup-settings', ['nice' => 10, 'ionice_class' => 3])->assertOk();
        foreach ([['nice' => true], ['nice' => false], ['ionice_class' => true], ['deleted_project_backup_days' => true]] as $body) {
            $response = $this->putJson('/api/system/backup-settings', $body);
            $this->assertSame(422, $response->getStatusCode(), json_encode($body).' was accepted');
            $response->assertJsonValidationErrors(array_keys($body));
        }
        $this->assertSame(10, $this->getJson('/api/system/backup-settings')->json('data.nice'));
        $this->assertSame(3, $this->getJson('/api/system/backup-settings')->json('data.ionice_class'));
    }

    public function test_kept_backups_stay_thirty_days_unless_told_otherwise(): void
    {
        config(['env.DELETED_PROJECT_BACKUP_DAYS' => null]);

        $this->assertSame(30, $this->getJson('/api/system/backup-settings')->json('data.deleted_project_backup_days'));

        config(['env.DELETED_PROJECT_BACKUP_DAYS' => '7']);

        $this->assertSame(7, $this->getJson('/api/system/backup-settings')->json('data.deleted_project_backup_days'));
    }

    public function test_the_retention_is_stored_wins_over_env_core_and_null_puts_it_back(): void
    {
        config(['env.DELETED_PROJECT_BACKUP_DAYS' => '7']);

        $response = $this->putJson('/api/system/backup-settings', ['deleted_project_backup_days' => 0]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(0, $response->json('data.deleted_project_backup_days'));
        $this->assertSame('0', Setting::get('deleted_project_backup_days'));
        $this->assertNull($response->json('data.nice'), 'the priorities are left as they were');

        $response = $this->putJson('/api/system/backup-settings', ['deleted_project_backup_days' => null]);

        $this->assertSame(7, $response->json('data.deleted_project_backup_days'));
        $this->assertNull(Setting::get('deleted_project_backup_days'));
    }

    public function test_a_retention_out_of_range_is_refused_with_a_problem(): void
    {
        foreach ([-1, 3651, 'soon'] as $days) {
            $response = $this->putJson('/api/system/backup-settings', ['deleted_project_backup_days' => $days]);

            $this->assertSame(422, $response->getStatusCode(), json_encode($days).' was accepted');
            $this->assertSame('deleted_project_backup_days', $response->json('problems.0.field'));
        }
        $this->assertSame(30, KeptBackupRetention::days());
    }
}
