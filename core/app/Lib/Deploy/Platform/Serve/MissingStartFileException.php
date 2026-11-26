<?php

namespace App\Lib\Deploy\Platform\Serve;

/** A build that left out the file the project's start command runs, which every recipe would run the same way. */
final class MissingStartFileException extends \RuntimeException {}
