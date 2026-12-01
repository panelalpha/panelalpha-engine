<?php

namespace App\Lib\Backup\Template;

use App\Lib\Project\ClassicAppType;
use App\Models\ProxyRule;
use App\Models\User;
use App\System\Project\Dind\AppDatabase;
use App\System\Services\Mysql;

/**
 * An empty project as it was before a fill from a template: the fields, document root, app port, routes, databases
 * and users the fill changes, so a failed fill can put them back and remove what it made.
 */
final readonly class FilledProject
{
    /**
     * @param  array<string, mixed>  $deploySnapshot
     * @param  array<string, mixed>  $details  the env, app login and database password fields
     * @param  list<string>  $databases
     * @param  list<string>  $users
     * @param  list<int>  $routes  the ids of its proxy rules
     */
    private function __construct(
        private User $project,
        private array $deploySnapshot,
        private array $details,
        private ?string $documentRoot,
        private array $databases,
        private array $users,
        private ?int $appPort,
        private array $routes,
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
            ],
            $project->getMainDomain()?->getDocumentRoot(),
            self::databasesOf($project),
            self::usersOf($project),
            $project->getAppPort(),
            self::routesOf($project),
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
        ProxyRule::forUser($this->project->username)->whereNotIn('id', $this->routes)->delete();
    }

    /** The fields the fill changed, its app port, its main domain's document root and its recorded WordPress, as they were. */
    public function restoreFields(ClassicAppType $appType): void
    {
        $project = $this->project;
        $project->restoreDeploySnapshot($this->deploySnapshot);
        $project->setAppPort($this->appPort);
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

    /** @return list<int> */
    private static function routesOf(User $project): array
    {
        return ProxyRule::forUser($project->username)->pluck('id')->map(intval(...))->all();
    }
}
