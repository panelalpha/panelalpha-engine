<?php

namespace App\System\Project\Dind;

/** A build the engine ran on the host (an install, a compile) exited non-zero: the app was never built, so it never started. */
final class HostBuildFailedException extends \Exception {}
