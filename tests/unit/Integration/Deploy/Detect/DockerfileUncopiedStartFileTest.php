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

    /** The checkout has a file of the start file's name at its root, and the image gets another one from below it. */
    public function test_a_copy_whose_destination_makes_the_start_file_keeps_the_dockerfile(): void
    {
        file_put_contents($this->dir.'/start.sh', "#!/bin/sh\n");
        mkdir($this->dir.'/backend/bin', 0o755, true);
        foreach (['start.sh', 'run.sh', 'requirements.txt', 'bin/docker-entrypoint'] as $file) {
            file_put_contents($this->dir.'/backend/'.$file, '');
        }
        $python = "FROM python:3.12\nWORKDIR /app\n";
        foreach ([
            'a directory into workdir' => $python."COPY backend/requirements.txt .\nCOPY backend/ .\nCMD [\"./start.sh\"]",
            'a directory to an absolute path' => $python."COPY backend /app\nENTRYPOINT [\"/app/bin/docker-entrypoint\"]",
            'a directory below workdir' => $python."COPY backend/bin bin\nENTRYPOINT [\"/app/bin/docker-entrypoint\"]",
            'a file to the start path' => $python."COPY backend/start.sh /app/start.sh\nCMD [\"/app/start.sh\"]",
            'a file renamed' => $python."COPY backend/run.sh ./start.sh\nCMD [\"./start.sh\"]",
            'a file into a directory' => $python."COPY backend/run.sh backend/start.sh ./\nCMD [\"./start.sh\"]",
            'workdir changed after the copy' => "FROM python:3.12\nWORKDIR /srv\nCOPY backend/ app/\nWORKDIR app\nCMD [\"./start.sh\"]",
            'a parent segment' => "FROM python:3.12\nWORKDIR /srv/app/tmp\nCOPY backend/ ../\nWORKDIR /srv/app\nCMD [\"./start.sh\"]",
            'the workdir of the image' => "FROM php:8.3-apache\nCOPY backend/start.sh /var/www/html/\nCMD [\"./start.sh\"]",
            'an undefined destination' => $python."COPY backend/ \$APP_HOME\nCMD [\"./start.sh\"]",
            'a workdir defined by an argument' => "FROM python:3.12\nARG HOME_DIR=/app\nWORKDIR \${HOME_DIR}\nCOPY backend/ /app/\nCMD [\"./start.sh\"]",
            'a glob below a directory' => $python."COPY backend/*.sh ./\nCMD [\"./start.sh\"]",
            'moved into place' => $python."COPY backend /tmp/backend\nRUN pip install x && mv /tmp/backend/* /app/\nCMD [\"./start.sh\"]",
            'parents' => $python."COPY --parents backend/start.sh /\nCMD [\"./start.sh\"]",
        ] as $case => $dockerfile) {
            $this->assertNull(DockerfileFinder::uncopiedStartFile($dockerfile, $this->dir), $case);
        }
    }

    public function test_a_copy_that_lands_elsewhere_or_lacks_the_file_does_not_provide_it(): void
    {
        file_put_contents($this->dir.'/start.sh', "#!/bin/sh\n");
        mkdir($this->dir.'/config');
        file_put_contents($this->dir.'/config/start.sh', '');
        file_put_contents($this->dir.'/config/app.ini', '');
        mkdir($this->dir.'/etc');
        file_put_contents($this->dir.'/etc/app.ini', '');
        foreach ([
            'another directory' => 'COPY config /etc/app',
            'a directory without it' => 'COPY etc/ .',
            'a file beside it' => 'COPY config/app.ini .',
        ] as $case => $copy) {
            $dockerfile = "FROM python:3.12\nWORKDIR /app\n{$copy}\nCMD [\"./start.sh\"]";
            $this->assertSame('./start.sh', DockerfileFinder::uncopiedStartFile($dockerfile, $this->dir), $case);
        }
    }

    /** Only a language's or an operating system's own image is known to hold no application. */
    public function test_a_base_image_that_may_carry_the_start_file_keeps_the_dockerfile(): void
    {
        $rest = "\nWORKDIR /app\nCOPY config.yml /app/config.yml\nENTRYPOINT [\"./docker-entrypoint.sh\"]";
        foreach (['ghcr.io/acme/app:1', 'acme/app', 'node:8-onbuild', '${BASE}', 'nginx:1.29', 'registry.example.org/python:3.12'] as $base) {
            $this->assertNull(DockerfileFinder::uncopiedStartFile('FROM '.$base.$rest, $this->dir), $base);
        }
        $this->assertNull(DockerfileFinder::uncopiedStartFile("FROM acme/app AS base\nFROM base AS final".$rest, $this->dir));

        foreach (['python:3.12', 'docker.io/library/ruby:3.3', 'node:${NODE_VERSION}-alpine', 'public.ecr.aws/docker/library/node:22',
            'mcr.microsoft.com/dotnet/aspnet:9.0', '--platform=linux/amd64 debian:bookworm'] as $base) {
            $this->assertSame('./docker-entrypoint.sh', DockerfileFinder::uncopiedStartFile('FROM '.$base.$rest, $this->dir), $base);
        }
        $this->assertSame('./docker-entrypoint.sh', DockerfileFinder::uncopiedStartFile("ARG BASE=ruby:3.3\nFROM \$BASE AS base\nFROM base".$rest, $this->dir));
        $this->assertSame('./docker-entrypoint.sh', DockerfileFinder::uncopiedStartFile('FROM python AS python'.$rest, $this->dir));
    }

    public function test_a_dockerfile_copying_the_application_from_a_subdirectory_is_found(): void
    {
        file_put_contents($this->dir.'/start.sh', "#!/bin/sh\n");
        mkdir($this->dir.'/backend');
        file_put_contents($this->dir.'/backend/start.sh', "#!/bin/sh\n");
        file_put_contents($this->dir.'/Dockerfile', "FROM python:3.12\nWORKDIR /app\nCOPY backend/ .\nCMD [\"./start.sh\"]\n");

        $this->assertSame('Dockerfile', DockerfileFinder::find($this->dir, ['dockerfile' => true]));
    }
}
