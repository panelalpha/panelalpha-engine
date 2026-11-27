<?php

namespace Tests\Unit\Deploy\Platform\Dockerfile;

use App\Lib\Deploy\Platform\Dockerfile\PythonInstall;
use PHPUnit\Framework\TestCase;

/**
 * The Maven and Gradle images are Debian/Ubuntu; an Alpine base takes apk.
 */
class PythonInstallTest extends TestCase
{
    public function test_a_debian_image_installs_python3_with_apt_and_drops_the_lists(): void
    {
        $command = PythonInstall::command('maven:3.9-eclipse-temurin-21');

        $this->assertStringStartsWith('apt-get update && apt-get install -y --no-install-recommends python3', $command);
        $this->assertStringContainsString('rm -rf /var/lib/apt/lists/*', $command);
    }

    public function test_an_alpine_image_installs_python3_with_apk(): void
    {
        $this->assertSame('apk add --no-cache python3', PythonInstall::command('maven:3.9-eclipse-temurin-21-alpine'));
    }
}
