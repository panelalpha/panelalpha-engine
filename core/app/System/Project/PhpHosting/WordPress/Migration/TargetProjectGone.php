<?php

namespace App\System\Project\PhpHosting\WordPress\Migration;

use App\Models\User;
use App\Models\WordpressMigration;
use RuntimeException;
use Throwable;

/**
 * The project an import writes into was deleted after the import created or chose it. Every later step then fails on
 * whatever the missing site answers, which names the destination's REST API or plugin rather than the cause, and a
 * resume can only fail the same way.
 */
final class TargetProjectGone extends RuntimeException
{
    /** Null while the project is there, or before the import has one. */
    public static function of(WordpressMigration $migration, ?Throwable $previous = null): ?self
    {
        $project = $migration->target_project;
        if (! is_string($project) || $project === ''
            || $migration->stepStatus(WordpressMigration::STEP_CREATE_PROJECT) !== WordpressMigration::STEP_STATUS_COMPLETED
            || User::existsByUsername($project)) {
            return null;
        }

        return new self(
            "The destination project '{$project}' no longer exists, so this import cannot go on. Cancel it to remove "
                .'what it left on the source site, or delete it, and start a new import.',
            0,
            $previous,
        );
    }
}
