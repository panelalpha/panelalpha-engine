<?php

/**
 * Re-derive the engine's failure sentence for a batch run's captured log.
 *
 * Runs the current `FailureOutput::select()` + `DeployFailureExplainer` over a
 * captured `deploy.log`, so a verdict recorded by an older engine can be
 * restated. It restates the reason only; the verdict stays.
 *
 * Usage:
 *   php scripts/tools/app-support-reason.php <deploy.log> [<deploy.log> ...]
 *
 * Run from the repository root (it needs core/vendor/autoload.php).
 *
 * Prints one JSON object per line, in argument order:
 *   {"file": ..., "rule": ..., "message": ..., "selected_first": ...}
 */

require __DIR__ . '/../../core/vendor/autoload.php';

use App\Lib\Deploy\DeployLog\DeployFailureExplainer;
use App\Lib\Deploy\DeployLog\FailureOutput;

foreach (array_slice($argv, 1) as $file) {
    $out = ['file' => $file, 'rule' => null, 'message' => null, 'selected_first' => null];

    if (!is_file($file)) {
        $out['error'] = 'missing';
        echo json_encode($out), "\n";
        continue;
    }

    $log = self_batch_log_only((string) file_get_contents($file));
    $selected = FailureOutput::select($log);
    $match = DeployFailureExplainer::match($selected);

    $out['selected_first'] = explode("\n", $selected)[0] ?? null;
    $out['rule'] = $match['rule'] ?? null;
    $out['message'] = $match['message'] ?? null;

    echo json_encode($out), "\n";
}

/**
 * The engine's own output, without this harness's lines.
 *
 * A `deploy.log` also holds the batch runner's `[inspect]`/`[create]`/... notes,
 * which `select()` would take for a failure. The harness's lines start with a
 * `[lowercase]` tag; the engine's are timestamped or raw output.
 */
function self_batch_log_only(string $log): string
{
    $kept = [];
    foreach (preg_split('/\r?\n/', $log) ?: [] as $line) {
        if (preg_match('/^\[(inspect|create|deploy|delete|health|http|orphan-cleanup)\]/', $line) === 1) {
            continue;
        }
        if (preg_match('/^=+ /', $line) === 1) {
            continue;
        }
        $kept[] = $line;
    }

    return implode("\n", $kept);
}
