<?php

namespace App\System\Project\Dind;

use App\Lib\Deploy\Platform\Runtime\NodeRuntime;
use App\Lib\Deploy\Platform\Serve\BuildOutput;
use App\Lib\Deploy\Platform\Serve\PlatformOutputSetting;

/**
 * The folders a project points its build's output at beside what the recipe reads, the `output-directory` setting and
 * the folder vercel.json or netlify.toml publishes, cleaned before a build like the recipe's own: only one below the
 * application that git tracks nothing in, so a source folder such as Vite's `public/` is never removed.
 */
final class ConfiguredOutput
{
    /** @param  \Closure(list<string>): ?list<string>  $trackedAmong  the paths git tracks among the checkout's paths given, null when it cannot tell */
    public function __construct(private readonly \Closure $trackedAmong) {}

    /**
     * $recipeFolders, what the recipe reads the build from, with every folder the project points the build at removed
     * from it unless git tracks nothing in it, and added when git tracks nothing in it; relative to the application in
     * $appRoot, each with the entries it keeps.
     *
     * @param  array<string, list<string>>  $recipeFolders
     * @return array<string, list<string>>
     */
    public function foldersToClean(array $recipeFolders, ?string $setting, string $appDir, string $appRoot): array
    {
        $folders = $recipeFolders;
        foreach (self::named($setting, $appDir) as $folder) {
            unset($folders[$folder]);
            if (($this->trackedAmong)([BuildOutput::under($appRoot, $folder)]) === []) {
                $folders[$folder] = $recipeFolders[$folder] ?? [];
            }
        }

        return $folders;
    }

    /** @return list<string> */
    private static function named(?string $setting, string $appDir): array
    {
        $named = [$setting, PlatformOutputSetting::read($appDir)?->directory];
        $folders = array_map(static fn (?string $folder): string => NodeRuntime::safeOutputDir(preg_replace('#^(?:\./)+#', '', (string) $folder), '.'), $named);

        return array_values(array_unique(array_filter($folders, static fn (string $folder): bool => $folder !== '.')));
    }
}
