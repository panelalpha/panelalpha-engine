<?php

namespace App\Exceptions;

use App\Lib\Deploy\DeployLog\DeployLock;
use App\Models\Task;

/**
 * A deploy asked for while another task holds the project's account - a deploy, an apply, a push, a delete.
 * HTTP answers 409 with the task to follow, or null when the holder has none (the deploy log follows it).
 */
class DeployBusyException extends \RuntimeException
{
    /** A deploy is running with no task to follow; its log follows it. */
    public const CODE = 'deploy_busy';

    /**
     * A deploy is queued or running as a task, which can be followed and cancelled. A running task nothing can stop is
     * answered `project_busy` with its `task_id`, so no cancel is offered that TaskCanceller then refuses.
     */
    public const TASK = 'deploy_busy_task';

    public readonly string $problemCode;

    public function __construct(string $username, public readonly ?Task $task)
    {
        $holder = $task === null ? DeployLock::heldBy($username) : null;
        $cancellable = $task !== null && ProjectBusyException::canBeCancelled($task);

        $this->problemCode = match (true) {
            $cancellable => self::TASK,
            $task !== null, $holder !== null => ProjectBusyException::CODE,
            default => self::CODE,
        };

        parent::__construct(match (true) {
            $task !== null => "Project '{$username}' is busy: ".ProjectBusyException::describe($task)
                .($cancellable ? '. Wait for it to finish, or cancel it if it is stuck.' : '. Wait for it to finish.'),
            $holder === DeployLock::HOLDER_DELETE => "Project '{$username}' is being deleted.",
            $holder !== null => "Project '{$username}' is busy: a {$holder} is running.",
            default => 'A deploy of this project is already running; its deploy log follows it.',
        }, 409);
    }

    /**
     * @return array{code: string, task_id?: int}
     */
    public function problem(): array
    {
        return ['code' => $this->problemCode] + ($this->task === null ? [] : ['task_id' => $this->task->id]);
    }
}
