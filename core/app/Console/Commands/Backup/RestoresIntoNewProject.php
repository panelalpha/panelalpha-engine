<?php

namespace App\Console\Commands\Backup;

use App\Exceptions\ProblemException;
use App\Lib\Limits\ResourceLimit;
use App\Lib\Project\NewProjectInput;
use App\Lib\Project\Restore\RestoreSource;
use App\Models\Backup as BackupRecord;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Throwable;

/** A backup restored into a new project from the command line: its name, domain and limits, and the outcome. */
trait RestoresIntoNewProject
{
    /** The new project's limits, with the options `project:limit:set` takes. */
    private static function limitOptions(): string
    {
        return implode('', array_map(
            static fn (ResourceLimit $limit): string => " {--{$limit->option}= : The new project's "
                .str_replace('-', ' ', $limit->option).($limit->unit === '' ? '' : ' in'.$limit->unit).'}',
            ResourceLimit::all()
        ));
    }

    /**
     * @param  \Closure(): User  $restore
     */
    private function reportRestore(BackupRecord $record, \Closure $restore): int
    {
        try {
            $target = $restore();
        } catch (ValidationException $e) {
            $this->error(self::reason($e));

            return 1;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $this->info("Backup {$record->id} restored into project '{$target->username}' ({$target->domain}).");

        return 0;
    }

    /**
     * The new project is of the source's kind, so its limits are checked as that kind's.
     *
     * @throws ValidationException
     */
    private function newProjectInput(RestoreSource $source, string $newUsername): NewProjectInput
    {
        $params = ['username' => strtolower(trim($newUsername))];
        $template = $source->template();
        if ($template !== null) {
            $params['template'] = $template;
        }
        $domain = $this->option('domain');
        if (is_string($domain) && trim($domain) !== '') {
            $params['domain'] = strtolower(trim($domain));
        }
        foreach (ResourceLimit::all() as $limit) {
            $value = $this->option($limit->option);
            if (is_string($value) && trim($value) !== '') {
                $params[$limit->key] = trim($value);
            }
        }

        return NewProjectInput::fromArray($params);
    }

    private static function reason(ValidationException $e): string
    {
        if ($e instanceof ProblemException && isset($e->problems[0]['message'])) {
            return (string) $e->problems[0]['message'];
        }

        $first = $e->errors();
        $messages = reset($first);

        return is_array($messages) && isset($messages[0]) ? (string) $messages[0] : $e->getMessage();
    }
}
