<?php

namespace App\Lib\Deploy\Health;

use App\Lib\Deploy\Plan\DeploySpec;
use App\Lib\Deploy\Platform\AppConfig\AppConfig;
use App\Lib\Deploy\Platform\AppConfig\LocalAppConfigSource;
use App\Lib\Deploy\Platform\LibraryRepository;
use App\Lib\Deploy\Platform\ProjectContext;
use App\Lib\Deploy\Platform\Runtime\DeclaredStartCommand;
use App\Lib\Deploy\Platform\Strategies;
use App\Lib\Deploy\Telemetry\DeployReport;

/**
 * A clean-exit restart loop of a library: the repository publishes a package with no start command of its own
 * ({@see LibraryRepository}), the deploy started its entry file, which loads the module and ends without a word
 * (expressjs/express: `node index.js` is `module.exports = require('./lib/express')`). The fix is another project, or a
 * start command, not anything in the output, which is empty.
 */
final class LibraryExit
{
    /** Opens the sentence a restart-loop check gains, and signs it in telemetry ({@see DeployReport}). */
    public const MARK = 'It exited without printing anything, and the repository is a library';

    /** The engine's own stage markers in the container output (`[panelalpha] start: serve`), which are not the program's. */
    private const ENGINE_LINE = '/^\[panelalpha\]/';

    /** Strategies that run what the repository itself says to run. */
    private const RUN_AS_THE_REPOSITORY_SAYS = [Strategies::COMPOSE, Strategies::DOCKERFILE, Strategies::PAEMD];

    /**
     * Whether the program itself printed nothing: no line, or only the engine's stage markers. Null output was not read,
     * so it says nothing.
     */
    public static function printedNothing(?string $output): bool
    {
        if ($output === null) {
            return false;
        }
        foreach (preg_split('/\R/', $output) ?: [] as $raw) {
            $line = trim(CliUsage::withoutLogPrefix($raw));
            if ($line !== '' && preg_match(self::ENGINE_LINE, $line) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether what $spec deployed from $checkout is a library with nothing to run, even though a recipe claimed it.
     * A deploy that left no spec says nothing.
     */
    public static function isLibrary(ProjectContext $checkout, ?DeploySpec $spec): bool
    {
        if ($spec === null || in_array($spec->strategy, self::RUN_AS_THE_REPOSITORY_SAYS, true)) {
            return false;
        }
        $app = $spec->appRoot === null ? $checkout : ProjectContext::at($checkout->path($spec->appRoot));

        return LibraryRepository::at($app, false)
            && DeclaredStartCommand::of($app) === null
            && ! self::configServes($checkout);
    }

    /** What the restart-loop check adds once the program printed nothing and the repository is a library. */
    public static function sentence(): string
    {
        return self::MARK.': it publishes a package and names no start command (a `start` script in package.json or a '
            .'Procfile `web:` line, for example), so what the deploy started loads the code and ends. A library '
            .'serves nothing by itself: deploy an application that uses it, or give this repository a start command '
            .'that runs a server.';
    }

    private static function configServes(ProjectContext $checkout): bool
    {
        $config = AppConfig::load(new LocalAppConfigSource, $checkout->projectDir, $checkout->sourceUrl);

        return $config?->serveCommand() !== null;
    }
}
