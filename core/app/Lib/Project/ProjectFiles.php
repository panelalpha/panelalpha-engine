<?php

namespace App\Lib\Project;

use App\Exceptions\NotFoundException;
use App\Lib\Helpers\FileStreamWrapper;
use App\Models\User;
use App\System;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/** File operations on a project that take more than one FileManager call; the API and the CLI share them. */
final class ProjectFiles
{
    /**
     * Store $file in $dir, a path already resolved inside the project.
     *
     * @return list<string> what the stored file's directives will not do ({@see htaccessWarnings()})
     */
    public static function upload(User $user, string $dir, UploadedFile $file): array
    {
        $htaccess = $file->getClientOriginalName() === '.htaccess';
        // Read before the move, which takes the uploaded file away.
        $contents = $htaccess ? (string) @file_get_contents((string) $file->getRealPath()) : '';
        $user->project()->fileManager()->moveUploadedFile($dir, $file);
        if (! $htaccess) {
            return [];
        }
        // Before the reload is scheduled: that forgets which PHP webserver this process read.
        $warnings = self::htaccessWarnings($user, rtrim($dir, '/').'/.htaccess', $contents);
        self::htaccessChanged($dir);

        return $warnings;
    }

    /**
     * Directives in the `.htaccess` at $path that the webserver of the project's PHP sites ignores (access control on
     * OpenLiteSpeed) or fails on (mod_php's on Apache), as warnings for the write that stored them; empty for any
     * other file or webserver.
     *
     * @return list<string>
     */
    public static function htaccessWarnings(User $user, string $path, string $contents): array
    {
        if (basename($path) !== '.htaccess') {
            return [];
        }
        try {
            $webserver = (new System)->webserver()->phpServingWebserver();
        } catch (\Exception $e) {
            Log::warning('Could not read which webserver serves PHP sites to check a .htaccess', ['path' => $path, 'error' => $e->getMessage()]);

            return [];
        }

        return [
            ...HtaccessAccessControl::warnings($user, $path, $contents, $webserver),
            ...HtaccessPhpDirectives::warnings($user, $path, $contents, $webserver),
        ];
    }

    /**
     * A stream path that reads the resolved file $path, or null when there is no such file. A path outside the
     * home is refused: the read follows symlinks, so the helper re-checks the resolved file as the account.
     */
    public static function readablePath(User $user, string $path, ?System $system = null): ?string
    {
        $files = $user->project($system ?? new System)->fileManager();
        if (! $files->isInsideHomeFile($path)) {
            return null;
        }

        FileStreamWrapper::register();
        FileStreamWrapper::confineToAccount($files->homeDirPath(), ...$files->accountIds());

        return 'rootfile://'.$path;
    }

    /** Like readablePath(), but $path is as the caller gave it, inside the project. */
    public static function readablePathOrFail(User $user, string $path): string
    {
        return self::readablePath($user, $user->project()->resolvePath($path))
            ?? throw new NotFoundException("File '{$path}' not found in project '{$user->username}'.");
    }

    /** OpenLiteSpeed reads .htaccess only on a reload. */
    public static function htaccessChanged(string $path): void
    {
        try {
            $system = new System;
            if ($system->webserver()->phpServingWebserver() === 'openlitespeed') {
                $system->webserver()->schedulePhpServerReloadInBackground();
            }
        } catch (\Exception $e) {
            Log::warning('Failed to schedule OpenLiteSpeed reload after .htaccess change', ['path' => $path, 'error' => $e->getMessage()]);
        }
    }
}
