<?php

namespace App\Lib\Deploy\Registry;

/** A registry's `WWW-Authenticate` answer: `Bearer realm="…",service="…",scope="…"` or `Basic realm="…"`. */
final class RegistryChallenge
{
    /** @param array<string, string> $params */
    private function __construct(public readonly string $scheme, private readonly array $params) {}

    public static function parse(string $header): ?self
    {
        if (preg_match('/^\s*(Bearer|Basic)\b(.*)$/is', $header, $match) !== 1) {
            return null;
        }
        preg_match_all('/([a-zA-Z_]+)\s*=\s*"([^"]*)"/', $match[2], $pairs, PREG_SET_ORDER);
        $params = [];
        foreach ($pairs as $pair) {
            $params[strtolower($pair[1])] = $pair[2];
        }

        return new self(ucfirst(strtolower($match[1])), $params);
    }

    public function isBearer(): bool
    {
        return $this->scheme === 'Bearer';
    }

    /** The token endpoint, with the service and the scope this pull needs; null when the realm is not a URL. */
    public function tokenUrl(string $repository): ?string
    {
        $realm = $this->params['realm'] ?? '';
        if (preg_match('#^https?://#i', $realm) !== 1) {
            return null;
        }
        $query = array_filter([
            'service' => $this->params['service'] ?? null,
            'scope' => $this->params['scope'] ?? "repository:{$repository}:pull",
        ]);

        return $realm.(str_contains($realm, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
