<?php

namespace App\Lib\Backup\Template;

use App\Lib\Project\ClassicAppType;
use App\Models\User;
use App\System;
use App\System\Project\Dind\AppDatabase;
use App\System\Project\Dind\Strategy\AccountSecrets;
use App\System\Project\RoutingBefore;
use App\System\Services\Mysql;

/**
 * An empty project as it was before a fill from a template: the fields, secrets salt, document root, app port, routes,
 * databases and users the fill changes, so a failed fill can put them back and remove what it made.
 */
final readonly class FilledProject
{
    /**
     * @param  array<string, mixed>  $deploySnapshot
     * @param  array<string, mixed>  $details  the env, app login, database password and secrets salt fields
     * @param  list<string>  $databases
     * @param  list<string>  $users
     */
    private function __construct(
        private User $project,
        private array $deploySnapshot,
        private array $details,
        private ?string $documentRoot,
        private array $databases,
        private array $users,
        private RoutingBefore $routing,
    ) {}

    public static function before(User $project): self
    {
        $details = $project->getDetails();

        return new self(
            $project,
            User::copiedDeploySnapshot($details),
            [
                ...User::copiedEnvDetails($details),
                'app_credentials' => $details['app_credentials'] ?? null,
                AppDatabase::PASSWORD_DETAIL => $details[AppDatabase::PASSWORD_DETAIL] ?? null,
                AccountSecrets::SALT_DETAIL => $details[AccountSecrets::SALT_DETAIL] ?? null,
            ],
            $project->getMainDomain()?->getDocumentRoot(),
            self::databasesOf($project),
            self::usersOf($project),
            RoutingBefore::of($project),
        );
    }

    /** @return list<string> every step that could not be undone */
    public function dropCreated(Mysql $mysql): array
    {
        $failures = [];
        foreach (array_diff(self::databasesOf($this->project), $this->databases) as $database) {
            $failures = [...$failures, ...self::attempt("dropping database '{$database}'", function () use ($mysql, $database): void {
                if ($mysql->databases()->databaseExists($database)) {
                    $mysql->databases()->deleteDatabase($database);
                }
                $this->project->mysqlDatabases()->where('database', $database)->delete();
            })];
        }
        foreach (array_diff(self::usersOf($this->project), $this->users) as $user) {
            $failures = [...$failures, ...self::attempt("dropping database user '{$user}'", function () use ($mysql, $user): void {
                $mysql->users()->deleteUser($user);
                $this->project->mysqlUsers()->where('user', $user)->delete();
            })];
        }

        return $failures;
    }

    /** The routes made to the application the fill started: a project that had none answers with its own page again. */
    public function dropCreatedRoutes(): void
    {
        $this->routing->dropCreatedRoutes();
    }

    /** Its domains served without detecting a route: an empty project has no application to route to. */
    public function serveAsBefore(System $system): void
    {
        $this->routing->serveAsBefore($system);
    }

    /** The fields the fill changed, its salt, app port, main domain's document root and recorded WordPress, as they were. */
    public function restoreFields(ClassicAppType $appType): void
    {
        $project = $this->project;
        $project->restoreDeploySnapshot($this->deploySnapshot);
        $project->setAppPort($this->routing->appPort);
        $project->setDetails([...$this->details, 'source' => null]);
        $project->save();
        $domain = $project->getMainDomain();
        if ($domain !== null && $this->documentRoot !== null && $domain->getDocumentRoot() !== $this->documentRoot) {
            $domain->setDocumentRoot($this->documentRoot);
            $domain->save();
        }
        $appType->forgetInstall($project);
    }

    /**
     * @param  callable(): void  $step
     * @return list<string>
     */
    public static function attempt(string $what, callable $step): array
    {
        try {
            $step();
        } catch (\Throwable) {
            return [$what];
        }

        return [];
    }

    /** @return list<string> */
    private static function databasesOf(User $project): array
    {
        return $project->mysqlDatabases()->pluck('database')->map(strval(...))->all();
    }

    /** @return list<string> */
    private static function usersOf(User $project): array
    {
        return $project->mysqlUsers()->pluck('user')->map(strval(...))->all();
    }
}
