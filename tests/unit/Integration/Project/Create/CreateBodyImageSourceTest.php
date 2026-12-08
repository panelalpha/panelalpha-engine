<?php

namespace Tests\Integration\Project\Create;

use App\Exceptions\ProblemException;
use App\Lib\Project\Create\CreateBody;
use Tests\TestCase;

/** An image source in the typed create and in a source change: a container project that builds nothing. */
class CreateBodyImageSourceTest extends TestCase
{
    public function test_an_image_source_creates_a_container_project(): void
    {
        $body = CreateBody::forCreate(['name' => 'tn8n', 'source' => ['type' => 'image', 'image' => 'n8nio/n8n:latest']]);

        $this->assertSame([], $this->problemsOf($body));
        $this->assertSame('container', $body->runtime());
        $this->assertSame('dind', $body->flat()['template']);
        $this->assertSame('n8nio/n8n:latest', $body->source()->image());
    }

    public function test_an_image_source_on_php_hosting_is_refused(): void
    {
        $problems = $this->problemsOf(CreateBody::forCreate(['name' => 'tn8n', 'runtime' => 'php_hosting', 'source' => ['type' => 'image', 'image' => 'nginx']]));

        $this->assertSame([['runtime', 'source_conflicts_with_runtime']], $this->fieldsAndCodes($problems));
    }

    public function test_a_build_recipe_or_stages_are_refused_while_env_vars_are_taken(): void
    {
        $problems = $this->problemsOf(CreateBody::forCreate([
            'name' => 'tn8n',
            'source' => ['type' => 'image', 'image' => 'nginx'],
            'build' => ['recipe' => 'php', 'stages' => ['build' => []], 'env_vars' => ['A' => 'b']],
        ]));

        $this->assertSame([['build.recipe', 'field_not_allowed'], ['build.stages', 'field_not_allowed']], $this->fieldsAndCodes($problems));
    }

    public function test_a_source_change_to_an_image_refuses_a_recipe_too(): void
    {
        $problems = $this->problemsOf(CreateBody::forAttach(['source' => ['type' => 'image', 'image' => 'nginx:1.28'], 'build' => ['recipe' => 'php']]));

        $this->assertSame([['build.recipe', 'field_not_allowed']], $this->fieldsAndCodes($problems));
    }

    public function test_a_key_of_another_source_type_is_refused(): void
    {
        $problems = $this->problemsOf(CreateBody::forCreate(['name' => 'x', 'source' => ['type' => 'image', 'image' => 'nginx', 'url' => 'https://example.com']]));

        $this->assertSame([['source.url', 'unknown_field']], $this->fieldsAndCodes($problems));
    }

    public function test_the_login_is_read_from_the_source(): void
    {
        $source = CreateBody::forCreate(['name' => 'x', 'source' => [
            'type' => 'image', 'image' => 'ghcr.io/acme/app:1', 'auth' => ['type' => 'token', 'username' => 'bot', 'token' => 'vault:k'],
        ]])->source();

        $this->assertSame(['bot', 'vault:k'], [$source->registryUsername(), $source->token()]);
    }

    /**
     * @param  list<array<string, mixed>>  $problems
     * @return list<array{0: string, 1: string}>
     */
    private function fieldsAndCodes(array $problems): array
    {
        return array_map(fn (array $p): array => [$p['field'], $p['code']], $problems);
    }

    /** @return list<array<string, mixed>> */
    private function problemsOf(CreateBody $body): array
    {
        try {
            $body->assertWellFormed();
        } catch (ProblemException $e) {
            return $e->problems;
        }

        return [];
    }
}
