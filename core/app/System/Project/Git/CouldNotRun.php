<?php

namespace App\System\Project\Git;

use App\Exceptions\DockerErrorException;

/**
 * Git never ran: the project's container is not running, or docker refused the exec; or it was cut off when the host's
 * root broker went away under it. An {@see Exception}, a 503 as a stopped container is, which says nothing about the
 * checkout, so nothing reads it as "no repository there".
 */
class CouldNotRun extends Exception
{
    /** runc refusing the exec, which the docker CLI prints without the daemon's own prefix. */
    private const EXEC_REFUSED = '/\bOCI runtime exec failed\b/i';

    /** pa-root losing the root broker under a running command, which a host restart does. */
    private const BROKER_GONE = '/\bpa-root: [^\n]*the root broker closed the connection/i';

    /** What a command cut off that way says first, since git's own first line ("Cloning into ...") names no cause. */
    public const INTERRUPTED_MESSAGE = 'Git was interrupted: the connection to the host closed while it ran, which '
        .'happens when the host restarts. Deploy again to retry.';

    /** pa-root finding no root broker to hand the command to. */
    private const BROKER_UNREACHABLE = '/\bpa-root: the root broker is not reachable\b/i';

    public static function inContainer(string $dockerError, bool $notRunning): self
    {
        $why = $notRunning
            ? 'the project\'s container is not running'
            : 'docker would not run it in the project\'s container';

        return new self('Git could not run: '.$why.' ('.trim($dockerError).')', 503);
    }

    /** A failed command's output that says pa-root found no root broker; null for any other. */
    public static function brokerUnreachable(string $output): ?self
    {
        return preg_match(self::BROKER_UNREACHABLE, $output) === 1
            ? new self('Git could not run: the host\'s root broker is not reachable. Try again once it is back.', 503)
            : null;
    }

    /** A failed command's output that is docker's, not git's; null when git ran and failed. */
    public static function fromOutput(string $output): ?self
    {
        if (DockerErrorException::meansContainerUnavailable($output)) {
            return self::inContainer($output, true);
        }

        if (preg_match(self::BROKER_GONE, $output) === 1) {
            return new self(self::INTERRUPTED_MESSAGE, 503);
        }

        return preg_match(self::EXEC_REFUSED, $output) === 1 ? self::inContainer($output, false) : null;
    }
}
