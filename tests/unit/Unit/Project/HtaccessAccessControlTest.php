<?php

namespace Tests\Unit\Project;

use App\Lib\Project\HtaccessAccessControl;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestNetwork;

/** Which `.htaccess` lines OpenLiteSpeed drops: the Apache access control, not its rewrite rules or comments. */
class HtaccessAccessControlTest extends TestCase
{
    public function test_the_access_control_directives_are_named_once_in_the_order_they_appear(): void
    {
        $contents = "# Require valid-user is a comment\n"
            ."RewriteEngine On\n"
            ."  authtype Basic\n"
            ."AuthName \"Members\"\n"
            ."AuthUserFile /home/alice/.htpasswd\r\n"
            ."<Files secret.txt>\n\tRequire all denied\n</Files>\n"
            ."Require valid-user\n"
            ."Order deny,allow\nDeny from all\nAllow from ".TestNetwork::PRIVATE_10."\nSatisfy any\n"
            ."AllowOverride All\n"
            ."DenyRule x\n";

        $this->assertSame(
            ['AuthType', 'AuthName', 'AuthUserFile', 'Require', 'Order', 'Deny', 'Allow', 'Satisfy'],
            HtaccessAccessControl::directivesIn($contents),
        );
    }

    public function test_rewrite_rules_alone_name_nothing(): void
    {
        $this->assertSame([], HtaccessAccessControl::directivesIn("RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteRule . /index.php [L]\n"));
    }
}
