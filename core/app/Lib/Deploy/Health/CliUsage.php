<?php

namespace App\Lib\Deploy\Health;

use App\Lib\Deploy\Telemetry\DeployReport;

/**
 * The help page of a command-line tool started without the command that runs its server: cobra's `Available Commands:`,
 * urfave/cli's `COMMANDS:`. It exits 0 over and over, and the page names the command to start it with.
 */
final class CliUsage
{
    /** Opens the sentence a restart-loop check gains, and signs it in telemetry ({@see DeployReport}). */
    public const MARK = 'It printed its command-line help and exited';

    /** Commands every CLI framework adds; none of them is what the program is for. */
    private const BUILT_IN = ['help', 'h', 'completion', 'version', 'man'];

    /** A command named like this starts a server whatever its description says. */
    private const SERVER_NAMES = ['serve', 'server', 'web', 'webserver', 'http', 'api', 'proxy', 'daemon', 'ui'];

    /**
     * A description that says the command starts a server ("Starts the proxy server", "Catalog API server"), not one
     * that uses a server elsewhere ("Log in to the server").
     */
    private const STARTS_A_SERVER = '/\b(?:serves?|serving|listens? on)\b'
        .'|\b(?:starts?|starting|runs?|launch(?:es|ing)?)\b(?:(?!\b(?:on|against|to|for|of)\b).)*\b(?:server|daemon|api|web ui|web interface)\b'
        .'|^(?!.*\b(?:to|from|on|of|with|an?|the)\b)(?:[\w-]+ ){0,3}(?:api|http|web|rest) server\.?$/i';

    /** At most this many server commands are named in the sentence. */
    private const MAX_NAMED = 4;

    /**
     * The commands the help page lists, in its order and without the framework's own, or null when the output holds
     * no help page: a `Usage:` line and a command list are both needed, a crash that prints its usage line has no list.
     *
     * @return list<array{name: string, about: string}>|null
     */
    public static function commands(string $output): ?array
    {
        $usage = false;
        $inList = false;
        $commands = [];
        foreach (preg_split('/\R/', $output) ?: [] as $raw) {
            $line = self::withoutLogPrefix($raw);
            if (preg_match('/^\s*usage:/i', $line) === 1) {
                $usage = true;
                $inList = false;

                continue;
            }
            if (preg_match('/^\s*(?:available commands|commands|subcommands)\s*:\s*$/i', $line) === 1) {
                $inList = true;

                continue;
            }
            if (! $inList) {
                continue;
            }
            if (preg_match('/^\s+([a-z][\w-]*)(?:\s*,\s*[\w-]+)*(?:\s{2,}|\t)(\S.*)$/i', $line, $match) !== 1) {
                $inList = false;

                continue;
            }
            $name = strtolower($match[1]);
            if (! in_array($name, self::BUILT_IN, true) && ! isset($commands[$name])) {
                $commands[$name] = ['name' => $name, 'about' => trim($match[2])];
            }
        }

        return $usage && $commands !== [] ? array_values($commands) : null;
    }

    /**
     * The commands that start a server, by name or by their own description.
     *
     * @param  list<array{name: string, about: string}>  $commands
     * @return list<string>
     */
    public static function servers(array $commands): array
    {
        $servers = [];
        foreach ($commands as $command) {
            if (in_array($command['name'], self::SERVER_NAMES, true)
                || preg_match(self::STARTS_A_SERVER, $command['about']) === 1) {
                $servers[] = $command['name'];
            }
        }

        return $servers;
    }

    /**
     * What the restart-loop check adds once the output is a help page: why it exits, and the command to start it with.
     *
     * @param  list<array{name: string, about: string}>  $commands
     */
    public static function sentence(array $commands): string
    {
        $servers = array_slice(self::servers($commands), 0, self::MAX_NAMED);
        $how = 'a Procfile `web:` line, or CMD in the Dockerfile';

        if ($servers === []) {
            return self::MARK.': it is a command-line tool, started without a command, and none of its commands says '
                .'it starts a server, so this repository may not be a web application. If one of its commands serves '
                ."HTTP, start the program with it ({$how}).";
        }

        $named = implode(' or ', array_map(static fn (string $name): string => "`{$name}`", $servers));

        return self::MARK.': it is a command-line tool, and the start command runs it without the command that starts '
            ."its server. Its help names {$named}; start the program with that command ({$how}).";
    }

    /** `app-1  | 2026-12-10T14:41:38.207971426Z text` from `docker compose logs --timestamps`, as `text`. */
    public static function withoutLogPrefix(string $line): string
    {
        $line = (string) preg_replace('/^[\w.-]+\s+\|\s?/', '', $line);

        return (string) preg_replace('/^\d{4}-\d\d-\d\dT[\d:.]+(?:Z|[+-]\d\d:\d\d)\s?/', '', $line);
    }
}
