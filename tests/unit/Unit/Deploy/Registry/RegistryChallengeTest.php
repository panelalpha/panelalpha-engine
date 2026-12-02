<?php

namespace Tests\Unit\Deploy\Registry;

use App\Lib\Deploy\Registry\RegistryChallenge;
use PHPUnit\Framework\TestCase;

class RegistryChallengeTest extends TestCase
{
    public function test_a_bearer_challenge_names_the_token_endpoint_with_its_service_and_scope(): void
    {
        $challenge = RegistryChallenge::parse('Bearer realm="https://auth.docker.io/token",service="registry.docker.io",scope="repository:library/nginx:pull"');

        $this->assertTrue($challenge?->isBearer());
        $this->assertSame(
            'https://auth.docker.io/token?service=registry.docker.io&scope=repository%3Alibrary%2Fnginx%3Apull',
            $challenge?->tokenUrl('library/nginx'),
        );
    }

    public function test_a_challenge_without_a_scope_asks_to_pull_the_repository(): void
    {
        $challenge = RegistryChallenge::parse('Bearer realm="https://ghcr.io/token",service="ghcr.io"');

        $this->assertSame('https://ghcr.io/token?service=ghcr.io&scope=repository%3Aacme%2Fapp%3Apull', $challenge?->tokenUrl('acme/app'));
    }

    public function test_a_basic_challenge_is_not_bearer(): void
    {
        $this->assertFalse(RegistryChallenge::parse('Basic realm="Registry Realm"')?->isBearer());
    }

    public function test_a_realm_that_is_not_a_url_gives_no_token_endpoint(): void
    {
        $this->assertNull(RegistryChallenge::parse('Bearer realm="/token"')?->tokenUrl('a/b'));
        $this->assertNull(RegistryChallenge::parse('Negotiate'));
    }
}
