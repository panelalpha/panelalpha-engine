<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposeFileInspector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * COMPOSE_PROFILES as compose reads it from the repository's `.env`: a service behind a profile the file turns on
 * runs, and a compose file whose services all wait for one is replaced by the placeholder only when none is on.
 */
class ComposeProfilesFromEnvFileTest extends TestCase
{
    /** @return iterable<string, array{string, list<string>}> */
    public static function envFiles(): iterable
    {
        yield 'plain' => ["COMPOSE_PROFILES=dev\n", ['dev']];
        yield 'export prefix' => ["export COMPOSE_PROFILES=dev\n", ['dev']];
        yield 'export prefix, quoted list' => ["export COMPOSE_PROFILES=\"dev, worker\"\n", ['dev', 'worker']];
        yield 'the last assignment wins' => ["COMPOSE_PROFILES=old\nCOMPOSE_PROFILES=new\n", ['new']];
        yield 'a trailing comment' => ["COMPOSE_PROFILES=dev # local\n", ['dev']];
        yield 'none' => ["OTHER=1\n", []];
    }

    /** @param list<string> $profiles */
    #[DataProvider('envFiles')]
    public function test_the_profiles_are_read_as_compose_reads_them(string $env, array $profiles): void
    {
        $this->assertSame($profiles, ComposeFileInspector::profilesFromEnvFile($env));
    }

    public function test_no_env_file_turns_on_no_profile(): void
    {
        $this->assertSame([], ComposeFileInspector::profilesFromEnvFile(null));
    }
}
