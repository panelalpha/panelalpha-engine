<?php

namespace Tests\Integration\Deploy\Detect;

use App\Lib\Deploy\Detect\DockerfileFinder;
use PHPUnit\Framework\TestCase;

/**
 * A Dockerfile that copies nothing in yet starts a file from the checkout is a workstation image: compose bind-mounts
 * the checkout over its WORKDIR. ifmeorg/ifme's, built on its own, failed every deploy at running with
 * `exec: "./docker-entrypoint.sh": stat ./docker-entrypoint.sh: no such file or directory`.
 */
final class DockerfileUncopiedStartFileTest extends TestCase
{
    /** ifmeorg/ifme's Dockerfile, cut to the instructions that matter. */
    private const IFME = "FROM ruby:3.3\n"
        . "RUN apt-get update -qq && \\\n    apt-get install -y build-essential libpq-dev\n"
        . "RUN mkdir /app\nWORKDIR /app\n"
        . "RUN gem install bundler -v 2.1.4\n"
        . "ENTRYPOINT [\"./docker-entrypoint.sh\"]\nCMD [\"bash\"]";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pa-dockerfile-start-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir . '/docker-entrypoint.sh', "#!/bin/sh\nexec \"\$@\"\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_ifme_starts_a_checkout_file_it_never_copies_in(): void
    {
        $this->assertSame('./docker-entrypoint.sh', DockerfileFinder::uncopiedStartFile(self::IFME, $this->dir));
    }

    /** So it is no candidate, and detection moves on to the stack the checkout itself shows. */
    public function test_such_a_dockerfile_is_not_found(): void
    {
        file_put_contents($this->dir . '/Dockerfile', self::IFME);

        $this->assertNull(DockerfileFinder::find($this->dir, ['dockerfile' => true]));
    }

    public function test_a_shell_form_cmd_counts_when_there_is_no_entrypoint(): void
    {
        file_put_contents($this->dir . '/start.sh', "#!/bin/sh\n");

        $this->assertSame('./start.sh', DockerfileFinder::uncopiedStartFile("FROM node:22\nWORKDIR /app\nCMD ./start.sh --port 80\n", $this->dir));
    }

    /**
     * Any COPY or ADD (from a stage, another image or the context) or a clone may put the file there, a base image may
     * ship one the checkout lacks, and an absolute path is the image's own.
     */
    public function test_a_dockerfile_that_could_have_the_file_is_kept(): void
    {
        foreach ([
            'context copy' => "FROM ruby:3.3\nWORKDIR /app\nCOPY . .\nENTRYPOINT [\"./docker-entrypoint.sh\"]",
            'stage copy' => "FROM ruby:3.3\nWORKDIR /app\nCOPY --from=acme/app:1 /app /app\nENTRYPOINT [\"./docker-entrypoint.sh\"]",
            'add' => "FROM ruby:3.3\nWORKDIR /app\nADD https://example.org/app.tar.gz /app/\nENTRYPOINT [\"./docker-entrypoint.sh\"]",
            'clone' => "FROM ruby:3.3\nRUN git clone https://github.com/acme/app /app\nWORKDIR /app\nENTRYPOINT [\"./docker-entrypoint.sh\"]",
            'absolute' => "FROM ruby:3.3\nENTRYPOINT [\"/docker-entrypoint.sh\"]",
            'base image file' => "FROM acme/app:1\nENTRYPOINT [\"./run.sh\"]",
            'no start' => "FROM ruby:3.3\nWORKDIR /app\n",
            'parent path' => "FROM ruby:3.3\nENTRYPOINT [\"./../docker-entrypoint.sh\"]",
        ] as $case => $dockerfile) {
            $this->assertNull(DockerfileFinder::uncopiedStartFile($dockerfile, $this->dir), $case);
        }
    }

    /** A COPY line inside a heredoc body is script text, not an instruction. */
    public function test_a_copy_in_a_heredoc_body_is_not_an_instruction(): void
    {
        $dockerfile = "FROM ruby:3.3\nWORKDIR /app\nRUN <<EOF\nCOPY . . # a shell line\nEOF\nENTRYPOINT [\"./docker-entrypoint.sh\"]";

        $this->assertSame('./docker-entrypoint.sh', DockerfileFinder::uncopiedStartFile($dockerfile, $this->dir));
    }
}
