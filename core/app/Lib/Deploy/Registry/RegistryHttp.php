<?php

namespace App\Lib\Deploy\Registry;

use App\Lib\Http\OutboundUrl;
use App\Lib\Net\EgressGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * One GET to a registry from core: every hop passes the outbound guard and is pinned to the address it checked, a
 * redirect is followed by hand, and the login goes only to the host it was given for. A blob redirects to a CDN.
 */
class RegistryHttp
{
    private const TIMEOUT_SECONDS = 15;

    private const MAX_BYTES = 4 * 1024 * 1024;

    /**
     * @param  array<string, string>  $headers
     *
     * @throws \InvalidArgumentException a hop the outbound guard refuses, or a body over the cap
     * @throws ConnectionException
     */
    public function get(string $url, array $headers = []): Response
    {
        $origin = self::hostOf($url);
        for ($hop = 0; $hop <= OutboundUrl::MAX_REDIRECTS; $hop++) {
            $response = $this->send($url, self::headersFor($url, $origin, $headers));
            if (! $response->redirect()) {
                return $response;
            }
            $url = OutboundUrl::absoluteUrl($url, (string) $response->header('Location'));
        }

        throw new \InvalidArgumentException('The registry redirected more than '.OutboundUrl::MAX_REDIRECTS.' times.');
    }

    /** @param array<string, string> $headers */
    private function send(string $url, array $headers): Response
    {
        $pin = EgressGuard::pin($url, ['https']);
        $options = [
            'allow_redirects' => false,
            'on_headers' => fn ($response) => self::refuseWhen((int) $response->getHeaderLine('Content-Length') > self::MAX_BYTES),
            'progress' => fn ($total, $downloaded) => self::refuseWhen($downloaded > self::MAX_BYTES),
        ];
        if ($pin !== null) {
            $options['curl'] = [CURLOPT_RESOLVE => [$pin]];
        }

        return Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(5)->withHeaders($headers)->withOptions($options)->get($url);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private static function headersFor(string $url, string $origin, array $headers): array
    {
        return self::hostOf($url) === $origin ? $headers : array_diff_key($headers, ['Authorization' => true]);
    }

    private static function hostOf(string $url): string
    {
        $parts = parse_url($url);

        return strtolower((string) ($parts['host'] ?? '')).':'.($parts['port'] ?? '');
    }

    private static function refuseWhen(bool $overLimit): void
    {
        if ($overLimit) {
            throw new \InvalidArgumentException('The registry answered with more than '.intdiv(self::MAX_BYTES, 1048576).' MB.');
        }
    }
}
