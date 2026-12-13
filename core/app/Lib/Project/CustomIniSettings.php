<?php

namespace App\Lib\Project;

use App\Models\User;
use App\System;
use App\System\Project\CustomIniLock;
use App\System\Project\PhpHosting;
use Illuminate\Validation\ValidationException;

/**
 * A project's own php.ini directives, one set per installed PHP version.
 */
class CustomIniSettings
{
    public function __construct(private System $system) {}

    /**
     * @return array<array-key, mixed>
     */
    public function get(User $user, string $phpVersion): array
    {
        $this->requirePhpHosting($user);
        $this->requireInstalledVersion($phpVersion);

        return $user->project($this->system)->php()->getCustomIniSettings($phpVersion);
    }

    /**
     * Changes the named directives and keeps the others; null removes one. With $replace the settings are the whole
     * set instead, so an empty one clears it. The version is the identity of the set: other installed versions keep
     * theirs. The set is read and written back under one lock, so changes sent together are not lost.
     *
     * @param  array<string, ?string>  $settings
     */
    public function update(User $user, string $phpVersion, array $settings, bool $replace = false): void
    {
        $this->requirePhpHosting($user);
        $this->requireInstalledVersion($phpVersion);
        $php = $user->project($this->system)->php();

        CustomIniLock::hold((string) $user->username, function () use ($php, $phpVersion, $settings, $replace): void {
            $set = $replace ? [] : $php->getCustomIniSettings($phpVersion);
            foreach ($settings as $directive => $value) {
                unset($set[$directive]);
                if ($value !== null) {
                    $set[$directive] = $value;
                }
            }

            try {
                $php->updateCustomIniSettings($phpVersion, $set);
            } catch (ValidationException $e) {
                throw $e;
            } catch (\Exception $e) {
                throw ValidationException::withMessages([
                    'settings' => 'Could not set php.ini directives. '.$e->getMessage(),
                ]);
            }
        });
    }

    /** The file is mounted into the project's own PHP containers; a dind app's image never reads it. */
    private function requirePhpHosting(User $user): void
    {
        if (! $user->project($this->system)->runtime() instanceof PhpHosting) {
            throw ValidationException::withMessages([
                'project' => 'Custom PHP INI settings apply only to PHP hosting projects. '
                    .'A dind project runs PHP from its own image; set php.ini there.',
            ]);
        }
    }

    private function requireInstalledVersion(string $phpVersion): void
    {
        // Strict, as DomainPhpVersion: "8" must not pass for "8.0".
        if (! in_array($phpVersion, $this->system->php()->listAvailablePhpVersions(), true)) {
            throw ValidationException::withMessages([
                'php_version' => 'Invalid value',
            ]);
        }
    }
}
