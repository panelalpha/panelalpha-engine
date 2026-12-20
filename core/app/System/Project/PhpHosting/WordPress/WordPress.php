<?php

namespace App\System\Project\PhpHosting\WordPress;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System;
use App\System\Project\FileManager;
use App\System\Services\Mysql\DroppedDatabases;

/**
 * Install-scoped WordPress operations: path picks the install (null = main domain root), skipPlugins adds --skip-plugins
 * --skip-themes; modules share the WpCli, own no path or runner, and a non-zero exit is an Exception unless they say otherwise.
 */
final class WordPress
{
    public function __construct(
        private User $user,
        private WpCli $cli,
    ) {}

    public static function for(
        User $user,
        ?string $path = null,
        ?System $system = null,
        ?string $service = null,
        bool $skipPlugins = false,
    ): self {
        return new self($user, WpCli::for($user, $path, $system, $service, $skipPlugins));
    }

    public function cli(): WpCli
    {
        return $this->cli;
    }

    public function plugins(): Plugins
    {
        return new Plugins($this->cli);
    }

    public function themes(): Themes
    {
        return new Themes($this->cli);
    }

    public function packages(): PackageInstall
    {
        return new PackageInstall($this->user, $this->cli);
    }

    /**
     * A plugin or theme by wordpress.org slug, or from the ZIP a `url` or `file` names.
     *
     * @param  ExtensionPackage::PLUGIN|ExtensionPackage::THEME  $kind
     * @param  array<string, mixed>  $from
     * @return array<string, string|null>
     */
    public function installExtension(string $kind, array $from, bool $force = false): array
    {
        $source = PackageSource::of($from);
        if ($source !== null) {
            return $this->packages()->install($kind, $source, $force);
        }
        $extensions = $kind === ExtensionPackage::PLUGIN ? $this->plugins() : $this->themes();

        return $extensions->install((string) ($from['slug'] ?? ''), $force);
    }

    public function users(): Users
    {
        return new Users($this->cli, $this->user->username);
    }

    public function applicationPasswords(): ApplicationPasswords
    {
        return new ApplicationPasswords($this->cli);
    }

    public function core(): Core
    {
        return new Core($this->cli, function (string $path): void {
            DocrootPlaceholder::removeFrom($path, fn (): FileManager => $this->user->project()->fileManager());
            app(ClassicAppType::class)->recordInstall($this->user, $path);
        });
    }

    public function cache(): Cache
    {
        return new Cache($this->cli);
    }

    public function maintenance(): Maintenance
    {
        return new Maintenance($this->cli, new MaintenanceLock($this->cli->installKey()));
    }

    public function config(): Config
    {
        return new Config($this->cli);
    }

    public function autoUpdate(): AutoUpdate
    {
        return new AutoUpdate($this->cli);
    }

    public function options(): Options
    {
        return new Options($this->cli);
    }

    public function searchReplace(): SearchReplace
    {
        return new SearchReplace($this->cli);
    }

    public function language(): Language
    {
        return new Language($this->cli);
    }

    public function database(): Database
    {
        return new Database($this->cli, new DroppedDatabases(app(System::class)->mysql(), $this->user));
    }

    public function sso(): Sso
    {
        return new Sso($this->cli, $this->user);
    }
}
