<?php

namespace Tests\Support;

use App\System\Privileged;
use App\System\Privileged\ComposeStack;
use App\System\Privileged\RootAccountCompose;

/** A test account's one-file compose stack in `/home/<username>/project`, and the docker client the broker runs for it. */
final class AccountStack
{
    public static function directory(string $username): string
    {
        return "/home/{$username}/project";
    }

    public static function stack(string $username): ComposeStack
    {
        return new ComposeStack(self::directory($username), [], [self::directory($username).'/docker-compose.yml']);
    }

    public static function compose(string $username): RootAccountCompose
    {
        return Privileged::accountCompose($username, self::stack($username));
    }

    /**
     * The compose command a request runs, after `docker compose` and the stack's own options; [] for any other command.
     *
     * @param  list<string>  $argv
     * @return list<string>
     */
    public static function subcommand(array $argv): array
    {
        $client = LocalRoot::composeCommand($argv);
        if (($client[1] ?? null) !== 'compose') {
            return [];
        }
        $values = LocalRoot::values($argv);
        $envFiles = (int) ($values[4] ?? 0);
        $files = (int) ($values[5 + $envFiles] ?? 0);

        return array_values(array_slice($client, 4 + 2 * $envFiles + 2 * $files));
    }

    /**
     * {@see subcommand()} after `docker compose`, quoted as {@see LocalRoot::composeLine()} quotes a line; '' for any
     * other command.
     *
     * @param  list<string>  $argv
     */
    public static function bareLine(array $argv): string
    {
        $subcommand = self::subcommand($argv);

        return $subcommand === [] ? '' : implode(' ', array_map(escapeshellarg(...), ['docker', 'compose', ...$subcommand]));
    }

    /**
     * `docker compose` with the stack's own options, quoted as {@see LocalRoot::composeLine()} quotes it, then $words.
     */
    public static function line(string $username, string $words = ''): string
    {
        $directory = self::directory($username);

        return trim("'docker' 'compose' '--project-directory' '{$directory}' '-f' '{$directory}/docker-compose.yml' {$words}");
    }
}
