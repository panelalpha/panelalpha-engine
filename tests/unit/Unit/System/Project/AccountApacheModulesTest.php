<?php

namespace Tests\Unit\System\Project;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Apache refuses a whole .htaccess over a directive of a module it has not loaded, so the site answers 500: the
 * account's Apache loads the modules the shared one does for what sites commonly put there.
 */
class AccountApacheModulesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function dockerfiles(): array
    {
        return [
            'account image' => ['user-config/Dockerfile'],
            'account image, php-fpm and Apache' => ['user-config/Dockerfile-fpm-apache'],
            'project image' => ['user/default/project/Dockerfile'],
            'project image, php-fpm and Apache' => ['user/default/project/Dockerfile-fpm-apache'],
        ];
    }

    #[DataProvider('dockerfiles')]
    public function test_the_account_apache_loads_the_modules_htaccess_files_use(string $dockerfile): void
    {
        $contents = (string) file_get_contents(dirname(__DIR__, 5).'/templates/'.$dockerfile);
        $this->assertSame(1, preg_match('/^RUN a2enmod (.+)$/m', $contents, $m), "{$dockerfile} enables no Apache module");

        $enabled = preg_split('/\s+/', trim($m[1])) ?: [];
        foreach (['headers', 'rewrite'] as $module) {
            $this->assertContains($module, $enabled, "{$dockerfile} does not enable mod_{$module}");
        }
    }
}
