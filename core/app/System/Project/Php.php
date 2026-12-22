<?php

namespace App\System\Project;

use App\Lib\Project\CustomIniSettings;
use App\Models\Domain;
use App\System;
use App\System\Privileged;
use App\System\Privileged\AccountFiles;
use App\System\Project as UserProject;
use App\System\Project\PhpHosting\PhpErrorLogConfig;
use App\System\Project\PhpHosting\PhpHandlerNotRunning;
use App\System\Project\PhpHosting\PhpRuntime;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class Php
{
    public function __construct(
        private readonly UserProject $project,
    ) {}

    public function customIniFilePath(string $phpVersion): string
    {
        return $this->project->projectDirPath()."/php/{$phpVersion}/custom.ini";
    }

    /**
     * Empty for a version the project template did not ship, which has no file yet.
     *
     * @return array<string, string>
     */
    public function getCustomIniSettings(string $phpVersion): array
    {
        $iniFile = $this->customIniFilePath($phpVersion);
        if (! is_file($iniFile)) {
            return [];
        }

        $contents = @file_get_contents($iniFile);
        $directives = is_string($contents) ? self::directivesAsWritten($contents) : null;
        if ($directives === null) {
            throw self::invalidSettings('The custom PHP INI file is not valid INI.');
        }

        return $directives;
    }

    /**
     * @param  array<string, string>  $settings
     *
     * @throws \InvalidArgumentException
     * @throws ValidationException a name PHP does not know, or a value it cannot read
     */
    public function updateCustomIniSettings(string $phpVersion, array $settings): void
    {
        $contents = $this->encodeIniMap($settings);
        $stored = $this->storedCustomIniSettings($phpVersion);
        PhpDirectiveValues::refuseUnknownNames($settings, $stored, PhpDirectiveValues::namesOf($phpVersion));
        PhpDirectiveValues::refuseUnreadable($settings, $stored, fn (): ?string => $this->project->model()->getMainDomain()?->getDocumentRoot(), $this->phpHome(...));
        $this->refuseMissingScripts($settings, $stored);
        $this->applyPhpErrorLogConfig();
        $path = $this->customIniFilePath($phpVersion);
        $previous = is_file($path) ? file_get_contents($path) : false;
        $limitChanged = self::changesOpenBasedir($stored, $settings);
        file_put_contents($path, $contents);
        try {
            $this->followOpenBasedir($limitChanged);
            $this->reloadPhpConfig($phpVersion);
        } catch (\Throwable $e) {
            $this->putCustomIniBack($phpVersion, $path, $previous, $limitChanged);
            throw $e;
        }
    }

    /**
     * A save whose restart failed must not leave the refused directive written for the next restart to put in force.
     * The file goes back to what it was, and the handler is restarted on it where it still can be.
     */
    private function putCustomIniBack(string $phpVersion, string $path, string|false $previous, bool $limitChanged): void
    {
        if ($previous === false) {
            @unlink($path);
        } else {
            file_put_contents($path, $previous);
        }
        try {
            $this->followOpenBasedir($limitChanged);
            $this->reloadPhpConfig($phpVersion);
        } catch (\Throwable $e) {
            Log::warning("PHP {$phpVersion} settings of {$this->project->username()} were put back, but php-fpm could not be restarted on them: ".$e->getMessage());
        }
    }

    /**
     * Domain PHP directives: the per-document-root file PHP reads for web requests.
     * Two domains that share a document root share one set.
     *
     * @return array<string, string>
     */
    public function getDomainDirectives(Domain $domain): array
    {
        $this->requirePhpHosting();
        $path = $this->domainDirectivesPath($domain);
        $system = $this->project->system();
        if (! $system->fileExists($path)) {
            return [];
        }

        try {
            return $this->parseIniMap($system->fileGetContents($path));
        } catch (\InvalidArgumentException $e) {
            throw self::invalidSettings($e->getMessage());
        }
    }

    /**
     * The map is the whole set: a directive with an empty or null value is left out, as the per-version set drops one,
     * and an empty map removes the file.
     *
     * @param  array<string, ?string>  $settings
     */
    public function replaceDomainDirectives(Domain $domain, array $settings): void
    {
        $settings = array_filter($settings, static fn (?string $value): bool => $value !== null && $value !== '');
        $this->requirePhpHosting();
        $path = $this->domainDirectivesPath($domain);
        $system = $this->project->system();
        if (! $system->directoryExists(dirname($path))) {
            throw ValidationException::withMessages([
                'document_root' => 'Document root does not exist.',
            ]);
        }

        $limitChanged = true;
        if ($settings === []) {
            $this->removeDirectivesFile($system, $path);
        } else {
            if ($system->directoryExists($path)) {
                throw self::invalidSettings('The document root holds a folder named .user.ini, where the PHP settings file goes. Rename or remove that folder, then save again.');
            }
            $contents = $this->encodedDirectives($settings);
            $stored = $this->storedDomainDirectives($system, $path);
            PhpDirectiveValues::refuseUnknownNames($settings, $stored, PhpDirectiveValues::namesOf($domain->getPhpVersion()));
            PhpDirectiveValues::refuseSystemOnly($settings, $stored);
            PhpDirectiveValues::refuseUnreadable($settings, $stored, static fn (): string => $domain->getDocumentRoot(), $this->phpHome(...));
            $this->refuseMissingScripts($settings, $stored);
            $this->installDirectivesFile($contents, $path);
            $limitChanged = self::changesOpenBasedir($stored, $settings);
        }

        $this->followOpenBasedir($limitChanged);
        $this->reloadDomainPhpHandler($domain);
    }

    /**
     * @param  array<string, string>  $stored
     * @param  array<string, string>  $settings
     */
    private static function changesOpenBasedir(array $stored, array $settings): bool
    {
        return ($stored['open_basedir'] ?? '') !== ($settings['open_basedir'] ?? '');
    }

    /** Before the PHP handler restarts, so the vhost never names a prepend the new open_basedir keeps it from opening. */
    private function followOpenBasedir(bool $changed): void
    {
        if ($changed && $this->project->runtime() instanceof PhpHosting) {
            $this->project->system()->webserver()->followOpenBasedir($this->project->model());
        }
    }

    private function phpHome(): string
    {
        return PhpDirectiveValues::phpHome($this->project->system()->webserver()->phpServingWebserver(), $this->project->username());
    }

    /**
     * An auto_prepend_file or auto_append_file whose file is not there would stop every request of the site. Looked
     * for as the account, which is who PHP runs as.
     *
     * @param  array<string, string>  $settings
     * @param  array<string, string>  $stored
     *
     * @throws ValidationException
     */
    private function refuseMissingScripts(array $settings, array $stored): void
    {
        $errors = [];
        foreach (PhpDirectiveValues::scriptsToFind($settings, $stored) as $directive => $path) {
            if (! $this->project->fileManager()->isFile($path)) {
                $errors['settings.'.$directive] = PhpDirectiveValues::missingScript($directive, $path);
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, string>
     */
    private function storedCustomIniSettings(string $phpVersion): array
    {
        try {
            return $this->getCustomIniSettings($phpVersion);
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Empty when the file is missing or unreadable: a value can only be let through as already stored when it reads back.
     *
     * @return array<string, string>
     */
    private function storedDomainDirectives(System $system, string $path): array
    {
        try {
            return $system->fileExists($path) ? $this->parseIniMap($system->fileGetContents($path)) : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * php-fpm reads the file again within user_ini.cache_ttl, which the pool and the version's default.ini set to 3 s;
     * a handler that started before the pool carried it replaces its workers. lsphp restarts.
     */
    private function reloadDomainPhpHandler(Domain $domain): void
    {
        $phpVersion = $domain->getPhpVersion();
        if ($phpVersion !== null) {
            $this->reloadPhpHandler($phpVersion);
        }
    }

    private function removeDirectivesFile(System $system, string $path): void
    {
        if (! $system->fileExists($path)) {
            return;
        }
        $system->exec($this->isInTheHomeItself($path)
            ? Privileged::files()->removeIfExists($path)
            : $this->accountFiles()->removeIfExists($path));
    }

    /**
     * @param  array<string, string>  $settings
     */
    private function encodedDirectives(array $settings): string
    {
        try {
            return $this->encodeIniMap($settings);
        } catch (\InvalidArgumentException $e) {
            throw self::invalidSettings($e->getMessage());
        }
    }

    /** Written as the account, so a planted link reaches only the account's own files. */
    private function installDirectivesFile(string $contents, string $path): void
    {
        if ($this->isInTheHomeItself($path)) {
            $this->project->system()->filesystem()->writeFileReplacingPath($path, $contents, $this->accountOwner(), '644');

            return;
        }
        $accountFiles = $this->accountFiles();
        $temporary = tempnam(sys_get_temp_dir(), 'pa-ini-');
        if ($temporary === false || file_put_contents($temporary, $contents) === false) {
            throw self::invalidSettings('Could not write domain PHP directives.');
        }

        try {
            $this->project->system()->exec($accountFiles->writeFrom($temporary, $path, '644'));
        } finally {
            @unlink($temporary);
        }
    }

    /** The home is root's, so only root can write a document root there. */
    private function isInTheHomeItself(string $path): bool
    {
        return dirname($path) === rtrim($this->project->homeDirPath(), '/');
    }

    private function accountFiles(): AccountFiles
    {
        return Privileged::accountFiles(...$this->project->model()->linuxIds());
    }

    private function accountOwner(): string
    {
        return implode(':', $this->project->model()->linuxIds());
    }

    private static function invalidSettings(string $message): ValidationException
    {
        return ValidationException::withMessages([
            'settings' => $message,
        ]);
    }

    private function domainDirectivesPath(Domain $domain): string
    {
        return $this->project->fileManager()->resolvePath(self::domainDirectiveRelativePath($domain));
    }

    /**
     * The Engine's own record of a domain's directives, a shared document root once.
     *
     * @return list<string>
     */
    public function domainDirectiveRelativePaths(): array
    {
        $paths = [];
        foreach ($this->project->model()->domains as $domain) {
            $paths[self::domainDirectiveRelativePath($domain)] = true;
        }

        return array_keys($paths);
    }

    private static function domainDirectiveRelativePath(Domain $domain): string
    {
        return rtrim($domain->getDocumentRoot(), '/').'/.user.ini';
    }

    /**
     * Each value is written as given, so a line is refused when PHP would not read it back the same.
     *
     * @param  array<string, string>  $settings
     */
    private function encodeIniMap(array $settings): string
    {
        $lines = '';
        foreach ($settings as $key => $value) {
            if (! is_string($key) || $key === '' || strpbrk($key, "\r\n=") !== false || ! is_string($value)) {
                throw new \InvalidArgumentException('Invalid directive name.');
            }
            $line = $key.'='.$value;
            if (self::directivesAsWritten($line) !== [$key => $value]) {
                throw new \InvalidArgumentException("Invalid INI: PHP would not read \"{$line}\" as written.");
            }
            $lines .= $line."\n";
        }

        return $lines;
    }

    /**
     * Flat directives only. Sections are not part of the map.
     *
     * @return array<string, string>
     */
    private function parseIniMap(string $contents): array
    {
        if (trim($contents) === '') {
            return [];
        }

        $directives = self::directivesAsWritten($contents);
        if ($directives === null) {
            throw new \InvalidArgumentException('Directive file is not valid INI.');
        }

        return $directives;
    }

    /**
     * The values as written, since PHP reads `Off` as "" and `E_ALL` as a number; null for text PHP itself cannot read,
     * which would stop it reading the whole file.
     *
     * @return array<string, string>|null
     */
    private static function directivesAsWritten(string $contents): ?array
    {
        $written = self::parsedIni($contents, INI_SCANNER_RAW);
        if ($written === false || self::parsedIni($contents, INI_SCANNER_NORMAL) === false) {
            return null;
        }

        return self::flatDirectives($written);
    }

    /** @return array<mixed>|false */
    private static function parsedIni(string $contents, int $scannerMode): array|false
    {
        set_error_handler(static fn (): bool => true);
        try {
            return parse_ini_string($contents, true, $scannerMode);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param  array<mixed>  $parsed
     * @return array<string, string>
     */
    private static function flatDirectives(array $parsed): array
    {
        $flat = [];
        foreach ($parsed as $key => $value) {
            if (is_array($value)) {
                continue;
            }
            $flat[(string) $key] = (string) $value;
        }

        return $flat;
    }

    /**
     * A dind app runs PHP from its own image and reads none of these files, so
     * a write would succeed and change nothing ({@see CustomIniSettings}).
     */
    private function requirePhpHosting(): void
    {
        if (! $this->project->runtime() instanceof PhpHosting) {
            throw ValidationException::withMessages([
                'project' => 'Custom PHP INI settings apply only to PHP hosting projects. '
                    .'A dind project runs PHP from its own image; set php.ini there.',
            ]);
        }
    }

    /**
     * A settings change re-renders the error-log directives too, so a project
     * that predates them picks them up without a separate command.
     */
    private function applyPhpErrorLogConfig(): void
    {
        $runtime = $this->project->runtime();
        if ($runtime instanceof PhpHosting) {
            (new PhpErrorLogConfig)->apply($runtime);
        }
    }

    /**
     * With no handler running that version the file is saved and takes effect when one
     * uses it; that is logged so it is not a silent success.
     */
    private function reloadPhpHandler(string $phpVersion): void
    {
        $this->savedWithoutHandler(
            $phpVersion,
            fn (PhpRuntime $phpRuntime) => $phpRuntime->reloadPhpHandler($phpVersion)
        );
    }

    /**
     * A php.ini value is read when the handler starts: php-fpm reloads in place and lets the requests it serves finish
     * (a restart drops them with a 503), lsphp restarts. A version with no master running is started.
     */
    private function reloadPhpConfig(string $phpVersion): void
    {
        $this->savedWithoutHandler($phpVersion, static function (PhpRuntime $phpRuntime) use ($phpVersion): void {
            try {
                $phpRuntime->reloadPhpConfig($phpVersion);
            } catch (PhpHandlerNotRunning) {
                $phpRuntime->restartPhpHandler($phpVersion);
            }
        });
    }

    /** @param  callable(PhpRuntime): void  $apply */
    private function savedWithoutHandler(string $phpVersion, callable $apply): void
    {
        $runtime = $this->project->runtime();
        if (! $runtime instanceof PhpHosting) {
            return;
        }
        try {
            $apply($runtime->phpRuntime());
        } catch (PhpHandlerNotRunning) {
            Log::info(
                "PHP {$phpVersion} settings saved for {$this->project->username()}; no PHP handler of that version is running"
            );
        }
    }
}
