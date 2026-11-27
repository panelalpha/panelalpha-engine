<?php

namespace App\System\Privileged\Scripts;

use App\System\Project\Dind\LxcfsProc;

/** Read-only shell the engine runs without root. The root broker keeps its own copies for the host. */
final class HostReadings
{
    /** Which of {@see LxcfsProc::FILES} lxcfs serves, one per line. */
    public function lxcfsFiles(): string
    {
        return 'for f in '.implode(' ', LxcfsProc::FILES).'; do [ -f '.LxcfsProc::PROC_DIR.'/$f ] && echo "$f"; done; true';
    }
}
