<?php

namespace Tests\Support;

/**
 * config/core/nginx.conf as nginx reads it: the API server's body, config/core/nginx-api.conf mounted at
 * /etc/nginx/pa-api.conf, put where it is included at that line's indent. Null when the engine tree is not beside core/.
 */
final class CoreNginxConfig
{
    public const INCLUDE = 'include /etc/nginx/pa-api.conf;';

    public static function text(): ?string
    {
        $dir = __DIR__.'/../../../config/core';
        if (! is_file($dir.'/nginx.conf') || ! is_file($dir.'/nginx-api.conf')) {
            return null;
        }

        $api = (string) file_get_contents($dir.'/nginx-api.conf');

        return (string) preg_replace_callback(
            '/^([ \t]*)'.preg_quote(self::INCLUDE, '/').'$/m',
            fn (array $line): string => rtrim((string) preg_replace('/^(?=.)/m', $line[1], $api)),
            (string) file_get_contents($dir.'/nginx.conf'),
        );
    }
}
