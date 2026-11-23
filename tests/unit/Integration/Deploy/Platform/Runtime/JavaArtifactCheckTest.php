<?php

namespace Tests\Integration\Deploy\Platform\Runtime;

use App\Lib\Deploy\Platform\Runtime\JavaRuntime;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The build stage's check that a Java build produced a jar it can start, run against real trees.
 */
class JavaArtifactCheckTest extends TestCase
{
    /**
     * The build stage answers the same question before a container starts.
     *
     * hmislk/hmis is the shape of it: `mvn package` succeeds and writes
     * `target/hmis.war`, the start command then finds no jar, the container
     * restart-loops, and the deploy reports "the application is restarting,
     * not running" with the real reason buried in the container output.
     */
    public function test_a_build_that_produced_only_a_war_is_refused_at_the_build_stage(): void
    {
        [$status, $output] = $this->artifactCheckIn(['target/hmis.war' => 4000]);

        $this->assertSame(1, $status, 'a WAR-only build cannot be started with java -jar');
        $this->assertStringContainsString('produced a WAR (./target/hmis.war)', $output);
        $this->assertStringContainsString('servlet container', $output);
    }

    public function test_a_build_that_produced_nothing_at_all_is_refused(): void
    {
        [$status, $output] = $this->artifactCheckIn([]);

        $this->assertSame(1, $status);
        $this->assertStringContainsString('produced no jar', $output);
    }

    /**
     * Where the jar is belongs to the start command; this only decides whether
     * anything could ever be started. A jar four modules deep, or a wrapper jar
     * beside no build output, must not turn into a refusal here.
     */
    public function test_any_jar_anywhere_is_enough(): void
    {
        foreach ([['server/target/server.jar' => 40000], ['.mvn/wrapper/maven-wrapper.jar' => 60000]] as $files) {
            [$status, $output] = $this->artifactCheckIn($files);

            $this->assertSame(0, $status, implode(', ', array_keys($files)));
            $this->assertSame('', trim($output));
        }
    }

    /**
     * `extends: java` in a repository's own app config asks for the image and
     * the build, and its `serve` may not be a jar; the verdict is not ours to
     * make there.
     */
    public function test_a_repository_with_its_own_app_config_is_left_alone(): void
    {
        [$status] = $this->artifactCheckIn([
            '.panelalpha/panelalpha.yaml' => 200,
            'target/web.war' => 4000,
        ]);

        $this->assertSame(0, $status);
    }

    /**
     * Runs the real build-stage check against a real tree.
     *
     * @param array<string, int> $files relative path => size in bytes
     * @return array{0: int|null, 1: string} exit status, output
     */
    private function artifactCheckIn(array $files): array
    {
        $root = sys_get_temp_dir() . '/java-artifact-' . bin2hex(random_bytes(6));
        mkdir($root, 0o777, true);
        foreach ($files as $path => $size) {
            $full = $root . '/' . $path;
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0o777, true);
            }
            file_put_contents($full, str_repeat('x', $size));
        }

        $process = Process::fromShellCommandline(JavaRuntime::artifactCheckCommand(), $root);
        $process->run();
        $output = $process->getOutput() . $process->getErrorOutput();

        exec('rm -rf ' . escapeshellarg($root));

        return [$process->getExitCode(), $output];
    }
}
