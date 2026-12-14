<?php

namespace App\System\Project\PhpHosting;

use App\System\Project\PhpHosting;
use App\System\Project\PhpHosting\Services\Service;

/**
 * Private PHP handler stack inside the project container (fpm / lsphp / apache-in-container).
 */
interface PhpStack
{
    public function dockerfileTemplateName(): string;

    public function composeTemplateName(): string;

    public function applySettings(PhpHosting $project): void;

    /**
     * @return array<string, string>
     */
    public function entrypointInitScripts(PhpHosting $project): array;

    /**
     * The account's long-running processes.
     *
     * @return list<Service>
     */
    public function services(PhpHosting $project): array;

    public function waitForAllRunning(PhpHosting $project, int $tries = 12, int $intervalSeconds = 5): void;

    /** Whether the version's PHP handler runs, given the few seconds one started a moment ago takes. */
    public function isRunning(PhpHosting $project, string $phpVersion): bool;

    public function restartPhpHandler(PhpHosting $project, string $phpVersion): void;

    /** Stops a handler of $phpVersion still running once no domain uses it and its service is retired. */
    public function stopLeftoverHandler(PhpHosting $project, string $phpVersion): void;

    /**
     * The next request reads a changed document root's .user.ini: php-fpm within its short user INI cache, or by
     * replacing the workers of a handler that still caches it for five minutes; lsphp within its own short cache, or by
     * a restart where its ini lacks one.
     */
    public function reloadPhpHandler(PhpHosting $project, string $phpVersion): void;

    /**
     * The handler reads its php.ini (the project's default.ini) and pool again, keeping the requests it serves:
     * php-fpm reloads in place, lsphp restarts.
     */
    public function reloadPhpConfig(PhpHosting $project, string $phpVersion): void;
}
