<?php

namespace Tests\Support;

use App\System;
use App\System\Services\Webserver;

/**
 * Binds a System whose webserver only counts rebuilds and reloads, so a
 * proxy-rule change in a test never touches the webserver of this machine.
 * The host's listening sockets are whatever {@see hostListens()} says.
 */
trait RecordsWebserverApply
{
    /** @var \ArrayObject<string, int> */
    protected \ArrayObject $webserverCalls;

    /** @var \ArrayObject<string, string> `ss -Hln` output by -t / -u, and by `reloaded -t` once the webserver reloaded */
    protected \ArrayObject $hostSockets;

    protected function recordWebserverApply(): void
    {
        $calls = $this->webserverCalls = new \ArrayObject(['rebuild' => 0, 'reload' => 0, 'settle' => 0]);
        $sockets = $this->hostSockets = new \ArrayObject(['-t' => '', '-u' => '']);

        $this->app->instance(System::class, new class ($calls, $sockets) extends System {
            /**
             * @param \ArrayObject<string, int> $calls
             * @param \ArrayObject<string, string> $sockets
             */
            public function __construct(private \ArrayObject $calls, private \ArrayObject $sockets)
            {
            }

            public function execOnHost(string|array $cmd, array $env = [], int $timeout = 600): string
            {
                $cmd = HostCommand::argv($cmd);
                $cmd = (array) $cmd;
                if (($cmd[0] ?? null) !== 'ss') {
                    throw new \RuntimeException('unexpected host command: ' . implode(' ', $cmd));
                }

                return $this->sockets[(string) end($cmd)] ?? '';
            }

            public function webserver(): Webserver
            {
                return new class ($this, $this->calls, $this->sockets) extends Webserver {
                    /**
                     * @param \ArrayObject<string, int> $calls
                     * @param \ArrayObject<string, string> $sockets
                     */
                    public function __construct(System $system, private \ArrayObject $calls, private \ArrayObject $sockets)
                    {
                        parent::__construct($system);
                    }

                    public function rebuildConfig(?array $domains = null): void
                    {
                        $this->calls['rebuild']++;
                    }

                    public function scheduleWebserverReloadInBackground(bool $rebindIpListeners = false): void
                    {
                        $this->calls['reload']++;
                    }

                    public function reloadRouting(): void
                    {
                        $this->calls['settle']++;
                        if (isset($this->sockets['reloaded -t'])) {
                            $this->sockets['-t'] = $this->sockets['reloaded -t'];
                        }
                    }
                };
            }
        });
    }

    /** Lines as `ss -Hln` prints them, e.g. `'LISTEN 0 128 '.TestNetwork::ANY.':22 '.TestNetwork::ANY.':*'`. */
    protected function hostListens(string $tcp, string $udp = ''): void
    {
        $this->hostSockets['-t'] = $tcp;
        $this->hostSockets['-u'] = $udp;
    }

    /** What `ss -Hln -t` prints once the webserver has reloaded, as when it lets go of a rule switched off. */
    protected function hostListensAfterReload(string $tcp): void
    {
        $this->hostSockets['reloaded -t'] = $tcp;
    }

    protected function assertWebserverApplied(int $times): void
    {
        $this->assertSame(['rebuild' => $times, 'reload' => $times], array_intersect_key($this->webserverCalls->getArrayCopy(), ['rebuild' => 0, 'reload' => 0]));
    }
}
