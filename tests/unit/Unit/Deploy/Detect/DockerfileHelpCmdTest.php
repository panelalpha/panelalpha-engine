<?php

namespace Tests\Unit\Deploy\Detect;

use App\Lib\Deploy\Detect\DockerfileFinder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DockerfileHelpCmdTest extends TestCase
{
    /** ecoron/SerpScrap docker/Dockerfile, trimmed: the image prints its usage, docker/compose.yml says how to start it. */
    private const SERPSCRAP = <<<'DOCKERFILE'
FROM python:3.12-slim
WORKDIR /app
COPY serpscrap ./serpscrap
RUN pip install --no-cache-dir .
USER serpscrap
EXPOSE 8000 8001 8080
HEALTHCHECK --interval=30s CMD python -c "import serpscrap"
ENTRYPOINT ["serpscrap"]
CMD ["--help"]
DOCKERFILE;

    public function test_serpscraps_cmd_only_asks_for_help(): void
    {
        $this->assertTrue(DockerfileFinder::cmdOnlyAsksForHelp(self::SERPSCRAP));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function helpOnly(): array
    {
        return [
            'shell form' => ["FROM alpine\nENTRYPOINT [\"/tool\"]\nCMD --help\n"],
            'short flag' => ["FROM alpine\nENTRYPOINT [\"/tool\"]\nCMD [\"-h\"]\n"],
            'help command' => ["FROM alpine\nENTRYPOINT [\"/tool\"]\nCMD [\"help\"]\n"],
            'program and flag, no entrypoint' => ["FROM alpine\nCMD [\"/usr/local/bin/tool\", \"--help\"]\n"],
            'last stage of several' => ["FROM golang AS build\nCMD [\"go\", \"run\", \".\"]\nFROM alpine\nENTRYPOINT [\"/tool\"]\nCMD [\"--help\"]\n"],
        ];
    }

    #[DataProvider('helpOnly')]
    public function test_a_cmd_that_only_asks_for_help(string $dockerfile): void
    {
        $this->assertTrue(DockerfileFinder::cmdOnlyAsksForHelp($dockerfile));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function startsSomething(): array
    {
        return [
            'no cmd: the base image has one' => ["FROM nginx:alpine\nCOPY . /usr/share/nginx/html\n"],
            'entrypoint, no cmd' => ["FROM alpine\nENTRYPOINT [\"/warren\"]\n"],
            'server command' => ["FROM alpine\nENTRYPOINT [\"/tool\"]\nCMD [\"serve\"]\n"],
            'help after a command' => ["FROM alpine\nENTRYPOINT [\"/tool\"]\nCMD [\"serve\", \"--help\"]\n"],
            'the program alone, no entrypoint' => ["FROM alpine\nCMD [\"/tool\"]\n"],
            'help is only the build stage\'s' => ["FROM alpine AS tools\nCMD [\"--help\"]\nFROM alpine\nCMD [\"/server\"]\n"],
            'a server command after an inherited entrypoint' => ["FROM alpine AS base\nENTRYPOINT [\"/tool\"]\nFROM base\nCMD [\"serve\"]\n"],
        ];
    }

    #[DataProvider('startsSomething')]
    public function test_a_cmd_that_starts_something_or_no_cmd_at_all(string $dockerfile): void
    {
        $this->assertFalse(DockerfileFinder::cmdOnlyAsksForHelp($dockerfile));
    }

    public function test_an_entrypoint_inherited_from_an_earlier_stage_makes_a_lone_flag_the_whole_cmd(): void
    {
        $this->assertTrue(DockerfileFinder::cmdOnlyAsksForHelp("FROM alpine AS base\nENTRYPOINT [\"/tool\"]\nFROM base\nCMD [\"--help\"]\n"));
    }
}
