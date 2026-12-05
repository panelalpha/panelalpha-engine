<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The front and every webserver that answers visitors name themselves without a version: sites sent
 * `server: nginx/1.31.9`. (Open)LiteSpeed's own default, showVersionNumber 0, already does. No security header is added
 * to customers' sites here: HSTS or X-Frame-Options set for them can break a site that relies on the opposite.
 */
class WebserverVersionHiddenTest extends TestCase
{
    public function test_nginx_and_nginx_proxy_hide_their_version(): void
    {
        foreach (['webserver-nginx-proxy', 'webserver-nginx'] as $name) {
            $this->assertMatchesRegularExpression('/^http \{.*^    server_tokens off;$/ms', $this->template($name), $name);
        }
    }

    public function test_apache_names_only_itself(): void
    {
        $config = $this->template('webserver-apache');

        $this->assertMatchesRegularExpression('/^ServerTokens Prod$/m', $config);
        $this->assertMatchesRegularExpression('/^ServerSignature Off$/m', $config);
    }

    public function test_no_security_header_is_forced_on_customer_sites(): void
    {
        foreach (['virtualHost-nginx-proxy', 'virtualHost-nginx', 'virtualHost-apache', 'webserver-nginx-proxy', 'webserver-nginx', 'webserver-apache'] as $name) {
            $this->assertDoesNotMatchRegularExpression('/(?:add_header|Header\s+(?:always\s+)?set)\s+"?(?:Strict-Transport-Security|X-Frame-Options)/i', $this->template($name), $name);
        }
    }

    private function template(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3)."/templates/{$name}.blade.php");
    }
}
