<?php

namespace App\System\Project\Backup\Manifest;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System\Project as UserProject;

/**
 * An installed WordPress: the addresses it answers on, its core and WooCommerce versions, and, on PHP hosting, where it
 * sits below the main domain's directory. A container's WordPress is the one WP-CLI finds in its containers.
 */
final class WordPressSection implements ManifestSection
{
    private const array URL_OPTIONS = ['home', 'siteurl'];

    private WordPressReader $reader;

    public function __construct(?WordPressReader $reader = null)
    {
        $this->reader = $reader ?? new WordPressReader;
    }

    public function name(): string
    {
        return 'wordpress';
    }

    public function describe(UserProject $project): array
    {
        $user = $project->model();
        if ($project->runsInDind()) {
            return $this->containerSite($user);
        }
        if (ClassicAppType::of($user) !== ClassicAppType::WORDPRESS) {
            return [];
        }
        if (! $this->reader->isInstalled($user)) {
            return [];
        }

        return [
            ...$this->urls($user),
            'document_root' => self::belowMainDomain($user, self::documentRoot($user)),
            'install_path' => self::belowMainDomain($user, self::installPath($project)),
            ...$this->versions($user, $this->reader->version($user)),
        ];
    }

    /** @return array<string, mixed> empty when no container of the project holds an installed WordPress */
    private function containerSite(User $user): array
    {
        $version = $this->reader->version($user);
        if ($version === null || ! $this->reader->isInstalled($user)) {
            return [];
        }

        return [
            ...$this->urls($user),
            'document_root' => null,
            'install_path' => null,
            ...$this->versions($user, $version),
        ];
    }

    /** @return array{version: ?string, woocommerce: array{version: ?string}} */
    private function versions(User $user, ?string $version): array
    {
        return ['version' => $version, 'woocommerce' => ['version' => $this->reader->woocommerceVersion($user)]];
    }

    /** @return array<string, string> */
    private function urls(User $user): array
    {
        $urls = [];
        foreach (self::URL_OPTIONS as $option) {
            $urls[$option] = $this->reader->option($user, $option);
        }

        return $urls;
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
