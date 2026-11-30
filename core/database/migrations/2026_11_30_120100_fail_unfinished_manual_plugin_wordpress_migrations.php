<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * manual_plugin imports ran on a plugin the user installed by hand, which this engine no longer talks to, and they have
 * no wp-admin login to put PanelAlpha Migrator on the source instead. One still pending or running ends as failed here,
 * so it is not left waiting on a run that cannot go on; failed or not, such an import can only be cancelled.
 */
return new class extends Migration
{
    private const MESSAGE = 'This import used method manual_plugin, which this engine no longer runs: cancel it, and '
        .'start a new import with the source wp-admin login to bring the site over.';

    public function up(): void
    {
        $rows = DB::table('wordpress_migrations')
            ->where('method', 'manual_plugin')
            ->whereIn('status', ['pending', 'running'])
            ->get(['id', 'steps', 'step_log']);

        foreach ($rows as $row) {
            $log = json_decode((string) ($row->step_log ?? '[]'), true);
            $log = is_array($log) ? $log : [];
            $log[] = ['step' => self::stepAt($row->steps), 'status' => 'failed', 'message' => self::MESSAGE];

            DB::table('wordpress_migrations')->where('id', $row->id)->update([
                'status' => 'failed',
                'run_id' => null,
                'step_log' => json_encode($log),
                'updated_at' => now(),
            ]);
        }
    }

    /** Nothing to undo: a failed import stays failed, and the engine that runs manual_plugin can resume it. */
    public function down(): void {}

    /** The step the import had reached, for its log entry. */
    private static function stepAt(mixed $steps): string
    {
        $steps = json_decode((string) $steps, true);
        foreach (is_array($steps) ? $steps : [] as $step) {
            if (is_array($step) && ($step['status'] ?? null) !== 'completed' && is_string($step['name'] ?? null)) {
                return $step['name'];
            }
        }

        return 'resolve_source';
    }
};
