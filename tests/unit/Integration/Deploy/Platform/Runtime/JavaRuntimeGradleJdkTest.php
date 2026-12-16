<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The JDK a Gradle build resolves to, and the toolchain the project gets, pinned per build shape.
 */
class JavaRuntimeGradleJdkTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-characterise-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    /** @param array<string, string> $files */
    private function tree(array $files): string
    {
        foreach ($files as $relative => $contents) {
            $path = $this->dir.'/'.$relative;
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0o777, true);
            }
            file_put_contents($path, $contents);
        }

        return $this->dir;
    }

    public static function builds(): array
    {
        return [
            'no directory' => [[], true, [21, ''], null],
            'nothing declared' => [['build.gradle' => 'plugins {}'], false, [21, ''], '21-gradle'],
            'old source compatibility' => [['build.gradle' => 'sourceCompatibility = JavaVersion.VERSION_17'], false, [21, ''], '21-gradle'],
            'new source compatibility' => [['build.gradle.kts' => 'java { sourceCompatibility = "25" }'], false, [25, 'sourceCompatibility 25'], '25-gradle'],
            'underscored source compatibility' => [['build.gradle' => 'sourceCompatibility = JavaVersion.VERSION_1_8'], false, [21, ''], '21-gradle'],
            'uncatalogued toolchain' => [['build.gradle' => 'kotlin { jvmToolchain(19) }'], false, [21, ''], '21-gradle'],
            // FitNesse pins `languageVersion.set(11)`, which only a JDK 11 image satisfies: Gradle matches a
            // toolchain exactly, so neither 17 nor 21 would do.
            'old toolchain' => [['build.gradle' => "java { toolchain { languageVersion.set(JavaLanguageVersion.of(11)) } }"], false, [11, 'toolchain 11'], '11-gradle'],
            'old source compatibility is built on the default jdk' => [['build.gradle' => 'sourceCompatibility = 11'], false, [21, ''], '21-gradle'],
            'toolchain from properties' => [['build.gradle' => 'java { toolchain { languageVersion = JavaLanguageVersion.of(javaVersion) } }', 'gradle.properties' => "javaVersion=17\n"], false, [17, 'toolchain 17'], '17-gradle'],
            'toolchain through a script variable' => [[
                'build.gradle.kts' => 'val javaSource = providers.gradleProperty("java_source").get().toInt()\n'
                    .'java { toolchain { languageVersion.set(JavaLanguageVersion.of(javaSource)) } }',
                'gradle.properties' => "java_source=25\njava_target=25\n",
            ], false, [25, 'toolchain 25'], '25-gradle'],
            'toolchain in a Kotlin convention plugin' => [[
                'build.gradle.kts' => 'plugins { id("com.example.convention") }',
                'build-logic/build.gradle.kts' => 'plugins { `kotlin-dsl` }',
                'build-logic/src/main/kotlin/com/example/KotlinConventionPlugin.kt' => "class KotlinConventionPlugin {\n"
                    ."    fun apply() { kotlin { jvmToolchain(25) } }\n}",
            ], false, [25, 'toolchain 25'], '25-gradle'],
            'toolchain in a Groovy convention plugin' => [[
                'build.gradle' => 'plugins { id "com.example.convention" }',
                'buildSrc/src/main/groovy/com/example/JavaConventionPlugin.groovy' => "class JavaConventionPlugin {\n"
                    ."    void apply(project) { project.java { toolchain { languageVersion = JavaLanguageVersion.of(25) } } }\n}",
            ], false, [25, 'toolchain 25'], '25-gradle'],
            'unresolvable property' => [['build.gradle' => 'kotlin { jvmToolchain(missing) }'], false, [21, ''], '21-gradle'],
            'a convention plugin that names no toolchain' => [[
                'build.gradle.kts' => '',
                'build-logic/src/main/kotlin/Plugin.kt' => 'class Plugin { fun apply() { println("x") } }',
            ], false, [21, ''], '21-gradle'],
            // axelix pins Java 27 as a constant inside a buildSrc convention plugin, which neither a
            // gradle.properties lookup nor a numeric argument can follow.
            'toolchain from a script constant' => [
                [
                    'build.gradle.kts' => 'plugins { `java-library` }',
                    'buildSrc/src/main/kotlin/master-runtime.gradle.kts' => "val masterJavaVersion = 27\n\njava {\n    toolchain {\n        languageVersion = JavaLanguageVersion.of(masterJavaVersion)\n    }\n}\n",
                ],
                false,
                [27, 'toolchain 27'],
                '27-gradle',
            ],
            'uncatalogued script constant' => [
                ['build.gradle.kts' => 'val javaVersion = 19\njava { toolchain { languageVersion = JavaLanguageVersion.of(javaVersion) } }'],
                false,
                [21, ''],
                '21-gradle',
            ],
            'typed script constant' => [
                ['build.gradle.kts' => 'val javaVersion: Int = 25\njava { toolchain { languageVersion = JavaLanguageVersion.of(javaVersion) } }'],
                false,
                [25, 'toolchain 25'],
                '25-gradle',
            ],
            'properties win over a script constant' => [
                [
                    'build.gradle.kts' => 'val javaVersion = 27\njava { toolchain { languageVersion = JavaLanguageVersion.of(javaVersion) } }',
                    'gradle.properties' => "javaVersion=17\n",
                ],
                false,
                [17, 'toolchain 17'],
                '17-gradle',
            ],
            // MarginaliaSearch sets `jvmVersion = 27` in the root `ext { }` and reads it through
            // `rootProject.ext.jvmVersion`, which the gradle.properties lookup took for a name `rootProject`.
            'toolchain through a project property' => [
                [
                    'build.gradle' => "ext {\n    jvmVersion = 27\n}\n",
                    'third-party/symspell/build.gradle' => "java {\n    toolchain {\n        languageVersion.set(JavaLanguageVersion.of(rootProject.ext.jvmVersion))\n    }\n}\n",
                ],
                false,
                [27, 'toolchain 27'],
                '27-gradle',
            ],
            'properties win over a project property' => [
                [
                    'build.gradle' => "ext {\n    jvmVersion = 27\n}\n",
                    'app/build.gradle' => 'java { toolchain { languageVersion = JavaLanguageVersion.of(project.jvmVersion) } }',
                    'gradle.properties' => "jvmVersion=17\n",
                ],
                false,
                [17, 'toolchain 17'],
                '17-gradle',
            ],
            'uncatalogued project property' => [
                [
                    'build.gradle' => "ext {\n    jvmVersion = 19\n}\n",
                    'app/build.gradle' => 'java { toolchain { languageVersion = JavaLanguageVersion.of(project.ext.jvmVersion) } }',
                ],
                false,
                [21, ''],
                '21-gradle',
            ],
            'old wrapper' => [['build.gradle' => 'sourceCompatibility = 11', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-7.6.4-bin.zip\n"], false, [17, 'Gradle wrapper 7.6.4'], '17-gradle'],
            // Gradle 6.0 to 7.2 runs on 11 but not on 17.
            'ancient wrapper' => [['build.gradle' => '', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-6.9-all.zip\n"], false, [11, 'Gradle wrapper 6.9'], '11-gradle'],
            // A 5.x build is a Java 8 build: Apache Gobblin (5.6.4) breaks its Groovy on 17 and reads a JDK 8-only API on 11.
            'gradle 5 wrapper' => [['build.gradle' => '', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-5.6.4-bin.zip\n"], false, [8, 'Gradle wrapper 5.6.4'], '8-gradle'],
            // On 17 Gradle 4.10's Groovy 2.4 loses `FilterOutputStream.out` (OpenBoxes, 4.10.3).
            'gradle 4 wrapper' => [['build.gradle' => 'sourceCompatibility = 1.8', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-4.10.3-bin.zip\n"], false, [8, 'Gradle wrapper 4.10.3'], '8-gradle'],
            'gradle 5 wrapper, release 11 declared' => [['build.gradle' => 'sourceCompatibility = JavaVersion.VERSION_11', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-5.6.4-bin.zip\n"], false, [11, 'sourceCompatibility 11'], '11-gradle'],
            'old wrapper, newer release declared' => [['build.gradle' => 'sourceCompatibility = 17', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-6.9-bin.zip\n"], false, [17, 'sourceCompatibility 17'], '17-gradle'],
            'old wrapper, release past 17 declared' => [['build.gradle' => 'sourceCompatibility = 21', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-6.9-bin.zip\n"], false, [17, 'Gradle wrapper 6.9'], '17-gradle'],
            'wrapper 7.6, release 21 declared' => [['build.gradle' => 'sourceCompatibility = 21', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-7.6.4-bin.zip\n"], false, [17, 'Gradle wrapper 7.6.4'], '17-gradle'],
            'current wrapper' => [['build.gradle' => '', 'gradlew' => '#!/bin/sh', 'gradle/wrapper/gradle-wrapper.jar' => 'jar', 'gradle/wrapper/gradle-wrapper.properties' => "distributionUrl=https\\://services.gradle.org/distributions/gradle-8.14.3-bin.zip\n"], false, [21, ''], '21-gradle'],
            'subproject toolchain' => [['build.gradle' => '', 'app/build.gradle' => 'java { toolchain { languageVersion = JavaLanguageVersion.of(25) } }'], false, [25, 'toolchain 25'], '25-gradle'],
            'maven beside gradle' => [['pom.xml' => '<project><properties><maven.compiler.release>17</maven.compiler.release></properties></project>', 'build.gradle' => 'kotlin { jvmToolchain(25) }'], false, [25, 'toolchain 25'], '21-maven'],
        ];
    }

    /**
     * @param  array<string, string>  $files
     * @param  array{0: int, 1: string}  $jdk
     */
    #[DataProvider('builds')]
    public function test_the_gradle_jdk_is_pinned(array $files, bool $noDirectory, array $jdk, ?string $toolchain): void
    {
        $dir = $noDirectory ? '' : $this->tree($files);

        $this->assertSame($jdk, JavaRuntime::gradleJdk($dir));
        if ($toolchain !== null) {
            $this->assertSame($toolchain, JavaRuntime::toolchainFor($dir));
        }
    }
}
