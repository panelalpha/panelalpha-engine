<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\JavaPythonTooling;
use Tests\TestCase;

/**
 * Ranger generates a version annotation with `maven-antrun-plugin` and `python3`; only a build
 * that names the interpreter gets it, and a plain Java build keeps its image.
 */
class JavaPythonToolingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/pa-java-python-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
        parent::tearDown();
    }

    private function write(string $path, string $contents): void
    {
        $full = $this->dir.'/'.$path;
        if (! is_dir(dirname($full))) {
            mkdir(dirname($full), 0o755, true);
        }
        file_put_contents($full, $contents);
    }

    /** apache/ranger ranger-util/pom.xml: antrun's `<exec executable="python3" failonerror="true">`. */
    public function test_rangers_antrun_exec_of_python3_needs_python(): void
    {
        $this->write('ranger-util/pom.xml', <<<'XML'
            <project>
              <build><plugins><plugin>
                <artifactId>maven-antrun-plugin</artifactId>
                <configuration><target>
                  <exec executable="python3" failonerror="true">
                    <arg value="${project.basedir}/src/scripts/saveVersion.py" />
                  </exec>
                </target></configuration>
              </plugin></plugins></build>
            </project>
            XML);

        $this->assertTrue(JavaPythonTooling::needed($this->dir));
    }

    public function test_maven_exec_of_python_needs_python(): void
    {
        $this->write('pom.xml', '<project><build><plugins><plugin><configuration>'
            .'<executable>python</executable></configuration></plugin></plugins></build></project>');

        $this->assertTrue(JavaPythonTooling::needed($this->dir));
    }

    public function test_a_gradle_command_line_of_python3_needs_python(): void
    {
        $this->write('build.gradle', "tasks.register('annotation', Exec) { commandLine 'python3', 'saveVersion.py' }\n");

        $this->assertTrue(JavaPythonTooling::needed($this->dir));
    }

    public function test_a_plain_java_build_gets_no_python(): void
    {
        $this->write('pom.xml', '<project><build><plugins><plugin><artifactId>maven-compiler-plugin</artifactId>'
            .'<configuration><release>17</release></configuration></plugin></plugins></build></project>');
        $this->write('build.gradle', "plugins { id 'java' }\n// python3 is not run by this build\n");
        // A plugin that only mentions a version of Node is not a build step that runs anything.
        $this->write('module/pom.xml', '<project><build><plugin><artifactId>frontend-maven-plugin</artifactId>'
            .'<configuration><nodeVersion>v20.11.0</nodeVersion></configuration></plugin></build></project>');

        $this->assertFalse(JavaPythonTooling::needed($this->dir));
    }

    public function test_a_missing_directory_needs_nothing(): void
    {
        $this->assertFalse(JavaPythonTooling::needed($this->dir.'/nope'));
        $this->assertFalse(JavaPythonTooling::needed(''));
    }
}
