<?php

namespace App\Console\Commands\Wordpress;

use App\Exceptions\ProblemException;
use App\System\Project\PhpHosting\WordPress\Migration\MigrationStarter;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Starts a WordPress migration and queues its job, validated as the API does.
 * The wp-admin password comes from WORDPRESS_MIGRATE_PASSWORD or a silent
 * prompt — never as a positional argument.
 */
class WordpressMigrateCommand extends Command
{
    use ReadsMigrationSecret;

    protected $signature = 'wordpress:migrate
                            {url : Source WordPress site URL}
                            {username : wp-admin username on the source site}
                            {--login-url= : The login page, when it is not <url>/wp-login.php}
                            {--source-ip= : Reach the source at this public address with its own Host}
                            {--domain= : Domain the imported site gets (default: the source host without www.)}
                            {--project= : Import into this existing, empty classic project}
                            {--project-name= : Name of the project the import creates}';

    protected $description = 'Start a WordPress site migration and print its id';

    public function handle(MigrationStarter $starter): int
    {
        $password = $this->migrationPassword();
        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $migration = $starter->startFromInput($this->apiInput($password));
        } catch (ProblemException $e) {
            $this->error((string) $e->validator->errors()->first());

            return self::FAILURE;
        } catch (ValidationException $e) {
            foreach ($e->validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $this->line((string) $migration->id);

        return self::SUCCESS;
    }

    /**
     * The arguments and options under their API names, the empty ones left out.
     *
     * @return array<string, string>
     */
    private function apiInput(string $password): array
    {
        return array_filter([
            'url' => (string) $this->argument('url'),
            'login_url' => $this->option('login-url'),
            'username' => $this->argument('username'),
            'password' => $password,
            'source_ip' => $this->option('source-ip'),
            'domain' => $this->option('domain'),
            'project' => $this->option('project'),
            'project_name' => $this->option('project-name'),
        ], static fn (mixed $value): bool => is_string($value) && $value !== '');
    }
}
