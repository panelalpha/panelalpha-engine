<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System\Project as UserProject;
use App\System\Project\PhpHosting\WordPress\WordPress;

/** A PHP hosting WordPress: the addresses it answers on, and where it sits below the main domain's directory. */
final class WordPressSection implements ManifestSection
{
    private const array URL_OPTIONS = ['home', 'siteurl'];

    /** @var \Closure(User, string): string */
    private \Closure $option;

    /** @param (callable(User, string): string)|null $option reads one option of the project's WordPress */
    public function __construct(?callable $option = null)
    {
        $this->option = \Closure::fromCallable($option ?? self::wpCliOption(...));
    }

    public function name(): string
    {
        return 'wordpress';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();
        if ($project->runsInDind() || ClassicAppType::of($user) !== ClassicAppType::WORDPRESS) {
            return [];
        }

        return [
            ...$this->urls($user),
            'document_root' => self::belowMainDomain($user, self::documentRoot($user)),
            'install_path' => self::belowMainDomain($user, self::installPath($project)),
        ];
    }

    /** @return array<string, string> */
    private function urls(User $user): array
    {
        $urls = [];
        foreach (self::URL_OPTIONS as $option) {
            $urls[$option] = ($this->option)($user, $option);
        }

        return $urls;
    }

    private static function wpCliOption(User $user, string $option): string
    {
        return WordPress::for($user, ClassicAppType::installPathOf($user), skipPlugins: true)->options()->get($option)['value'];
    }

    /** The main domain's document root, below the home. */
    private static function documentRoot(User $user): ?string
    {
        return $user->getMainDomain()?->getDocumentRoot();
    }

    /** The directory WordPress was installed into, below the home; the document root when none was recorded. */
    private static function installPath(UserProject $project): ?string
    {
        $user = $project->model();
        $recorded = ClassicAppType::installPathOf($user);
        if ($recorded === null) {
            return self::documentRoot($user);
        }
        $home = rtrim($project->homeDirPath(), '/');

        return str_starts_with($recorded, $home.'/') ? substr($recorded, strlen($home)) : null;
    }

    /** $path relative to the main domain's directory: '' for the directory itself, null for a path outside it. */
    private static function belowMainDomain(User $user, ?string $path): ?string
    {
        $domain = $user->getMainDomain()?->domain;
        if ($path === null || $domain === null) {
            return null;
        }
        $directory = '/'.$domain;
        $path = rtrim($path, '/');
        if ($path === $directory) {
            return '';
        }

        return str_starts_with($path, $directory.'/') ? substr($path, strlen($directory) + 1) : null;
    }
}
