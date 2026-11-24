<?php

namespace App\Lib\Deploy\Health\Explainers;

use App\Lib\Deploy\Health\Explainer;
use App\Lib\Deploy\Health\ProbedResponse;
use App\Lib\Deploy\Platform\ProjectContext;

/**
 * Whether a 5xx is the application's own or the engine's proxy answering for a container that never
 * came up: the proxy answers with no upstream in milliseconds, which no application does.
 */
final class ServerErrorExplainer implements Explainer
{
    /** Faster than this and no application produced it -- it is the proxy. */
    private const PROXY_SECONDS = 0.01;

    /** What a proxy answers when nothing is behind it; never a plain 500. */
    private const GATEWAY_STATUSES = [502, 503, 504];

    /** A proxy's stock error page (nginx, Envoy, Traefik, HAProxy) or a bare status phrase; an app's own page is none of these. */
    private const PROXY_BODY = '/<title>\s*50[234]\b[^<]*<\/title>|<center>(?:nginx|openresty)\b|upstream connect error|no healthy upstream'
        .'|no available server|No server is available to handle this request|^\s*(?:50[234]\s*)?(?:Bad Gateway|Service Unavailable'
        .'|Gateway Time-?out)\s*$/i';

    public function id(): string
    {
        return 'server-error';
    }

    /** Without a response time, either case is possible; a fast one that carries the app's own page is still the app's. */
    public function explain(ProjectContext $context, ProbedResponse $response): array
    {
        $gateway = in_array($response->status, self::GATEWAY_STATUSES, true);

        if ($gateway && $response->respondedWithin(self::PROXY_SECONDS) && self::proxyPage($response->body)) {
            $ms = max(1, (int) round($response->time * 1000));

            return [
                'detail' => "The {$response->status} came back in about {$ms}ms -- too fast for the application "
                    .'to have answered. A proxy returned it -- the engine\'s, or one the image runs in front of '
                    .'the app -- because nothing answered behind it: the container never started or is crash-looping.',
                'fix' => 'Read the container\'s STARTUP output with `docker logs` -- not the application log -- '
                    .'to see why the entrypoint died; the app-restart-looping check names the service when it '
                    .'is still looping.',
            ];
        }

        if ($response->time > 0.0 || ! $gateway) {
            return [
                'detail' => 'The application accepted the request and its own code answered '.$response->status
                    .', so this is a fault inside the running container.',
                'fix' => 'Read the application log.',
            ];
        }

        return [
            'detail' => 'A '.$response->status.' here is either the application failing after it accepted the '
                .'request, or the engine\'s proxy answering for an app port nothing is bound to.',
            'fix' => 'If it returned in a few milliseconds it is the proxy with no upstream -- check `docker logs` '
                .'for a container that did not start; otherwise read the application log.',
        ];
    }

    private static function proxyPage(string $body): bool
    {
        return trim($body) === '' || preg_match(self::PROXY_BODY, $body) === 1;
    }
}
