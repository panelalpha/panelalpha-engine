<?php

namespace Tests\Integration\WordpressMigration;

use App\Models\WordpressMigration;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationTarget;
use Illuminate\Support\Facades\DB;

/**
 * An import stored with manual_plugin cannot go on once the engine installs the source plugin itself: the upgrade ends
 * one still pending or running as failed, says why in its log, and leaves every other record as it was.
 */
class WordpressMigrationManualPluginRecordsTest extends WordpressMigrationTestCase
{
    private const MIGRATION = 'database/migrations/2026_11_30_120100_fail_unfinished_manual_plugin_wordpress_migrations.php';

    public function test_an_unfinished_manual_plugin_import_ends_as_failed_with_the_reason_logged(): void
    {
        $pending = $this->manual(WordpressMigration::STATUS_PENDING, completed: 0);
        $running = $this->manual(WordpressMigration::STATUS_RUNNING, completed: 6);
        $done = $this->manual(WordpressMigration::STATUS_COMPLETED, completed: 0);
        $failed = $this->manual(WordpressMigration::STATUS_FAILED, completed: 0);
        $wpAdmin = WordpressMigration::start('https://wp.com', 'admin', 'secret', MigrationTarget::newProject('wp.com', null));

        (require base_path(self::MIGRATION))->up();

        $this->assertSame(WordpressMigration::STATUS_FAILED, $pending->fresh()->status);
        $this->assertSame(WordpressMigration::STATUS_FAILED, $running->fresh()->status);
        $this->assertNull($running->fresh()->run_id);
        $this->assertSame(
            [['step' => 'resolve_source', 'status' => 'failed', 'message' => 'This import used method manual_plugin, which this engine no longer runs: cancel it, and start a new import with the source wp-admin login to bring the site over.']],
            $pending->fresh()->step_log,
        );
        $this->assertSame('migrate_database', $running->fresh()->step_log[0]['step'] ?? null, 'logged at the step it had reached');
        $this->assertSame(WordpressMigration::STATUS_COMPLETED, $done->fresh()->status);
        $this->assertSame([], $failed->fresh()->step_log);
        $this->assertSame(WordpressMigration::STATUS_PENDING, $wpAdmin->fresh()->status);
        $this->assertSame([], $wpAdmin->fresh()->step_log);
    }

    /** A record as manual_plugin stored it: verify_source_plugin where install_source_plugin is now. */
    private function manual(string $status, int $completed): WordpressMigration
    {
        $migration = WordpressMigration::start('https://wp.com', null, null, MigrationTarget::newProject('wp.com', null));
        $steps = [];
        foreach ($migration->steps as $i => $step) {
            $name = $step['name'] === WordpressMigration::STEP_INSTALL_SOURCE_PLUGIN ? 'verify_source_plugin' : $step['name'];
            $steps[] = ['name' => $name, 'status' => $i < $completed ? WordpressMigration::STEP_STATUS_COMPLETED : WordpressMigration::STEP_STATUS_PENDING];
        }
        DB::table('wordpress_migrations')->where('id', $migration->id)->update([
            'method' => 'manual_plugin',
            'status' => $status,
            'steps' => json_encode($steps),
            'run_id' => $status === WordpressMigration::STATUS_RUNNING ? 'run-1' : null,
        ]);

        return $migration->fresh();
    }
}
