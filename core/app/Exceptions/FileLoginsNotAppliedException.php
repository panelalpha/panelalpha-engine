<?php

namespace App\Exceptions;

use App\Models\User;
use App\System\Project\FileLogins;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The project's new state is saved, but its FTP and SFTP logins could not follow it. Answered 503: applying the state
 * again is safe, so the caller repeats the same request.
 */
class FileLoginsNotAppliedException extends RuntimeException
{
    private readonly string $fileLogins;

    public function __construct(private readonly User $user, string $done, Throwable $cause)
    {
        parent::__construct("{$done}, but its FTP and SFTP logins could not be changed to match: "
            .$cause->getMessage().' Send the same request again.', 503, $cause);
        $this->fileLogins = FileLogins::state($user);
    }

    public function report(): void
    {
        Log::error("FTP/SFTP logins of {$this->user->username} could not follow the project: ".$this->getPrevious()?->getMessage());
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['message' => $this->getMessage(), 'file_logins' => $this->fileLogins], 503);
    }
}
