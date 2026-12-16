<?php

namespace App\Lib\Deploy;

use App\Exceptions\ProblemException;
use App\System;

/** A deploy run beside a PHP webserver switch builds for a webserver whose configuration is not written yet. */
class WebserverSwitchWait
{
    public const WAIT_SECONDS = 900;

    public const POLL_SECONDS = 5;

    /**
     * @param  callable(string): void  $log
     * @param  callable(): void  $beforePause  throws to stop waiting
     * @return bool whether it waited, and so whether the switch rebuilt the project meanwhile
     *
     * @throws ProblemException 409 webserver_switching when the switch outlasts the wait
     */
    public function untilFinished(callable $log, callable $beforePause): bool
    {
        $waited = 0;
        while ($this->switchRunning()) {
            if ($waited === 0) {
                $log('Waiting for the PHP webserver switch to finish before deploying.');
            }
            if ($waited >= self::WAIT_SECONDS) {
                throw ProblemException::conflict(
                    'webserver',
                    'webserver_switching',
                    "The PHP webserver was still being switched after {$waited} s; deploy again once the switch has finished.",
                );
            }
            $beforePause();
            $this->pause(self::POLL_SECONDS);
            $waited += self::POLL_SECONDS;
        }

        return $waited > 0;
    }

    protected function switchRunning(): bool
    {
        return app(System::class)->isChangeWebserverScriptRunning();
    }

    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }
}
