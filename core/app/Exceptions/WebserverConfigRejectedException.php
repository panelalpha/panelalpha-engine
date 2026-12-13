<?php

namespace App\Exceptions;

/**
 * nginx refused the rendered configuration (`nginx -t` failed), so no reload was sent and the running webserver
 * keeps its configuration; a reload sent anyway is acknowledged and silently dropped. nginx's output names
 * other accounts' files, so it goes to the engine log only. HTTP answers 409 with {@see self::CODE}; a queued
 * job fails with the message.
 */
class WebserverConfigRejectedException extends \RuntimeException
{
    public const CODE = 'webserver_config_rejected';

    /**
     * @param  ?string  $verdict  nginx's line when it stopped at the file this change rendered, which is the caller's
     *                            own: it was not put in place, so the message says why
     */
    public function __construct(?string $verdict = null)
    {
        parent::__construct($verdict === null
            ? 'The webserver refused its new configuration (`nginx -t` failed), so it was not reloaded: '
                .'the sites keep the configuration they had, and this change is not served. '
                .'What nginx said is in the engine log.'
            : 'The webserver refused the configuration this change renders (`nginx -t` failed), so it was not put in '
                .'place: the sites keep the configuration they had, and this change is not served. nginx said: '.$verdict,
            409
        );
    }
}
