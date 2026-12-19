<?php

namespace Tests\Integration\Deploy\Detect;

use App\Lib\Deploy\Detect\DockerfileFinder;
use PHPUnit\Framework\TestCase;

/**
 * A Dockerfile that never copies in the file it starts, though the checkout has it, is a workstation image: compose
 * bind-mounts the checkout over its WORKDIR. ifmeorg/ifme's, built on its own, failed every deploy at running with
 * `exec: "./docker-entrypoint.sh": stat ./docker-entrypoint.sh: no such file or directory`; DeepInsight-AI/DeepBI's and
 * openaustralia/morph's, which copy only a lockfile, with `exec: "/app/bin/docker-entrypoint": no such file`.
 */
final class DockerfileUncopiedStartFileTest extends TestCase
{
    /** ifmeorg/ifme's Dockerfile, cut to the instructions that matter. */
    private const IFME = "FROM ruby:3.3\n"
        ."RUN apt-get update -qq && \\\n    apt-get install -y build-essential libpq-dev\n"
        ."RUN mkdir /app\nWORKDIR /app\n"
        ."RUN gem install bundler -v 2.1.4\n"
        ."ENTRYPOINT [\"./docker-entrypoint.sh\"]\nCMD [\"bash\"]";

    /** DeepInsight-AI/DeepBI's Dockerfile.template, cut: only the requirements file goes in, `COPY . /app` is commented out. */
    private const DEEPBI = "FROM python:3.8.18-slim\n"
        ."EXPOSE 8338 8339 8340\n"
        ."RUN apt-get update && apt-get install -y --no-install-recommends \\\n  curl \\\n  libpq-dev\n"
        ."# COPY --chown=deepbi . /app\n"
        ."COPY ./vrequment.txt /app/vrequment.txt\n"
        ."WORKDIR /app\n"
        ."RUN pip install -r vrequment.txt\n"
        ."ENTRYPOINT [\"/app/bin/docker-entrypoint\"]\nCMD [\"server\"]\n";

    /** openaustralia/morph's development Dockerfile (8643e2a), cut: the Gemfiles go in for `bundle install`, nothing else. */
    private const MORPH = "FROM ruby:3.0.7\n"
        ."ARG UID=1000\n"
        ."WORKDIR /app\n"
        ."USER deploy\n"
        ."COPY --chown=deploy:deploy Gemfile /app/Gemfile\n"
        ."COPY --chown=deploy:deploy Gemfile.lock /app/Gemfile.lock\n"
        ."RUN echo \"Install gems...\" \\\n    && bundle install\n"
        ."ENTRYPOINT [\"/app/bin/docker-entrypoint\"]\n"
        ."CMD [\"bin/rails\", \"server\", \"-p\", \"3000\"]";

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/pa-dockerfile-start-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
        file_put_contents($this->dir.'/docker-entrypoint.sh', "#!/bin/sh\nexec \"\$@\"\n");
        mkdir($this->dir.'/bin');
        file_put_contents($this->dir.'/bin/docker-entrypoint', "#!/bin/bash\nexec \"\$@\"\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->dir));
    }

    public function test_ifme_starts_a_checkout_file_it_never_copies_in(): void
    {
        $this->assertSame('./docker-entrypoint.sh', DockerfileFinder::uncopiedStartFile(self::IFME, $this->dir));
    }

    /** So it is no candidate, and detection moves on to the stack the checkout itself shows. */
    public function test_such_a_dockerfile_is_not_found(): void
    {
        file_put_contents($this->dir.'/Dockerfile', self::IFME);

        $this->assertNull(DockerfileFinder::find($this->dir, ['dockerfile' => true]));
    }

    public function test_a_shell_form_cmd_counts_when_there_is_no_entrypoint(): void
    {
        file_put_contents($this->dir.'/start.sh', "#!/bin/sh\n");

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

    public function test_deepbi_and_morph_start_a_checkout_file_under_workdir_they_copy_only_a_lockfile_beside(): void
    {
        $this->assertSame('/app/bin/docker-entrypoint', DockerfileFinder::uncopiedStartFile(self::DEEPBI, $this->dir));
        $this->assertSame('/app/bin/docker-entrypoint', DockerfileFinder::uncopiedStartFile(self::MORPH, $this->dir));
    }

    /** DeepBI keeps only Dockerfile.template, which detection read as a Dockerfile variant and built for five minutes. */
    public function test_deepbi_template_is_not_found(): void
    {
        file_put_contents($this->dir.'/Dockerfile.template', self::DEEPBI);

        $this->assertNull(DockerfileFinder::find($this->dir, ['dockerfile.template' => true]));
    }

    public function test_a_relative_workdir_is_joined_onto_the_one_before(): void
    {
        $dockerfile = "FROM python:3.12\nWORKDIR /srv\nWORKDIR app\nCOPY requirements.txt .\nENTRYPOINT [\"/srv/app/bin/docker-entrypoint\"]";

        $this->assertSame('/srv/app/bin/docker-entrypoint', DockerfileFinder::uncopiedStartFile($dockerfile, $this->dir));
    }

    /** Whatever could put the file under WORKDIR keeps the Dockerfile a candidate. */
    public function test_a_dockerfile_that_could_put_the_file_under_workdir_is_kept(): void
    {
        $head = "FROM python:3.12\nWORKDIR /app\nCOPY requirements.txt /app/\n";
        $start = "ENTRYPOINT [\"/app/bin/docker-entrypoint\"]\n";
        foreach ([
            'its directory' => 'COPY bin /app/bin',
            'the file itself' => 'COPY bin/docker-entrypoint /app/bin/',
            'the whole context' => 'COPY --chown=app . /app',
            'a glob' => 'COPY b* /app/',
            'an undefined variable' => 'COPY ${SRC} /app/',
            'another stage' => 'COPY --from=build /out /app',
            'an archive' => 'ADD release.tar.gz /app',
            'a heredoc' => "COPY <<EOF /app/bin/docker-entrypoint\n#!/bin/sh\nEOF",
            'a run that writes it' => 'RUN printf "#!/bin/sh\\n" > /app/bin/docker-entrypoint',
        ] as $case => $line) {
            $this->assertNull(DockerfileFinder::uncopiedStartFile($head.$line."\n".$start, $this->dir), $case);
        }

        foreach ([
            'outside workdir' => "FROM python:3.12\nWORKDIR /srv\nENTRYPOINT [\"/app/bin/docker-entrypoint\"]",
            'no workdir' => "FROM python:3.12\nENTRYPOINT [\"/app/bin/docker-entrypoint\"]",
            'workdir of an earlier stage' => "FROM python:3.12 AS build\nWORKDIR /app\nFROM python:3.12\nENTRYPOINT [\"/app/bin/docker-entrypoint\"]",
            'a variable workdir' => "FROM python:3.12\nWORKDIR \$HOME/app\nENTRYPOINT [\"/app/bin/docker-entrypoint\"]",
        ] as $case => $dockerfile) {
            $this->assertNull(DockerfileFinder::uncopiedStartFile($dockerfile, $this->dir), $case);
        }
    }
}
