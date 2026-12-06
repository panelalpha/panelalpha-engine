<?php

namespace Tests\Integration\System;

use Tests\TestCase;

/**
 * server_tokens off hides nginx's version from the Server header only: fastcgi_params still hands PHP
 * SERVER_SOFTWARE=nginx/<version>, which a site prints in phpinfo() and error pages.
 */
class NginxServerSoftwareTest extends TestCase
{
    public function test_every_php_location_names_nginx_without_its_version(): void
    {
        $templates = glob(dirname(base_path()).'/templates/{,*/}*.blade.php', GLOB_BRACE) ?: [];
        $seen = 0;
        foreach ($templates as $template) {
            $lines = file($template, FILE_IGNORE_NEW_LINES) ?: [];
            foreach ($lines as $i => $line) {
                if (trim($line) !== 'include fastcgi_params;') {
                    continue;
                }
                $seen++;
                $this->assertSame(
                    'fastcgi_param  SERVER_SOFTWARE nginx;',
                    trim($lines[$i + 1] ?? ''),
                    basename($template).':'.($i + 2),
                );
            }
        }

        $this->assertGreaterThan(0, $seen, 'no template includes fastcgi_params');
    }
}
