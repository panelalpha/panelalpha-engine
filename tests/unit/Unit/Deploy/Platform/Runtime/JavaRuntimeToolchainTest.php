<?php

namespace Tests\Unit\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use PHPUnit\Framework\TestCase;

/**
 * A build tool the catalogue lists no toolchain for, and the toolchains offered.
 */
class JavaRuntimeToolchainTest extends TestCase
{
    public function test_a_tool_the_catalogue_has_no_toolchain_for_gets_maven(): void
    {
        $this->assertSame(JavaRuntime::MAVEN, JavaRuntime::toolchain('ant', 17));
    }

    public function test_a_gradle_toolchain_the_catalogue_does_not_list_gets_the_gradle_image(): void
    {
        $this->assertNotContains('9-gradle', JavaRuntime::toolchains());

        $this->assertSame(JavaRuntime::GRADLE_IMAGE, JavaRuntime::imageTag('9-gradle'));
    }

    /**
     * FitNesse pins `languageVersion.set(11)`. Gradle matches a toolchain exactly, so the 17 image answers
     * `Cannot find a Java installation ... languageVersion=11` and only a JDK 11 image builds it.
     */
    public function test_an_old_gradle_toolchain_has_its_own_image(): void
    {
        $this->assertContains('11-gradle', JavaRuntime::toolchains());

        $this->assertSame('gradle:8-jdk11', JavaRuntime::imageTag('11-gradle'));
    }

    /** A wrapper older than Gradle 6.0 (OpenBoxes' 4.10.3, Apache Gobblin's 5.6.4) is a Java 8 build. */
    public function test_a_wrapper_older_than_gradle_6_has_a_jdk_8_image(): void
    {
        $this->assertContains('8-gradle', JavaRuntime::toolchains());

        $this->assertSame('gradle:8-jdk8', JavaRuntime::imageTag('8-gradle'));
    }

    public function test_the_supported_versions_are_the_toolchains(): void
    {
        $versions = (new JavaRuntime)->supportedVersions();

        $this->assertContains(JavaRuntime::defaultToolchain(), $versions);
        foreach ($versions as $version) {
            $this->assertMatchesRegularExpression('/^\d+-(maven|gradle)$/', $version);
        }
    }
}
