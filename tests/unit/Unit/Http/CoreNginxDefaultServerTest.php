<?php

namespace Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/**
 * :2011 hands every request to the API server on :80 with the client's Host. nginx picks a server by exact name before
 * it falls back to the default one, so a server from elsewhere named `localhost` (the one the nginx package puts in
 * conf.d/default.conf) answered `Host: localhost` with its own 404 page instead of the API.
 */
class CoreNginxDefaultServerTest extends TestCase
{
    private function config(): string
    {
        $path = __DIR__.'/../../../../config/core/nginx.conf';
        if (! is_file($path)) {
            $this->markTestSkipped('config/core/nginx.conf is not beside core/ here');
        }

        return (string) file_get_contents($path);
    }

    public function test_no_server_from_the_packages_conf_d_is_loaded(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '~^\s*include\s+/etc/nginx/conf\.d/~m',
            $this->config(),
            'the nginx package keeps a server named localhost in conf.d/default.conf'
        );
    }

    public function test_the_api_server_on_port_80_answers_every_host(): void
    {
        $config = $this->config();
        preg_match_all('~^\s*listen\s+(?:'.preg_quote(TestNetwork::LOOPBACK, '~').':)?80\b([^;]*);~m', $config, $listens);

        $this->assertCount(1, $listens[0], 'one server listens on :80');
        $this->assertStringContainsString('default_server', $listens[1][0]);
        $this->assertDoesNotMatchRegularExpression('~^\s*server_name\s+[^;]*\blocalhost\b~m', $config);
    }

    public function test_port_2011_forwards_to_the_api_server_on_port_80(): void
    {
        $this->assertMatchesRegularExpression('~proxy_pass\s+http://'.preg_quote(TestNetwork::LOOPBACK, '~').'(?::80)?;~', $this->config());
    }
}
