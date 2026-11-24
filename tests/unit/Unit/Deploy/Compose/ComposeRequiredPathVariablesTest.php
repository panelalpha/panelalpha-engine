<?php

namespace Tests\Unit\Deploy\Compose;

use App\Lib\Deploy\Compose\ComposePlaceholders;
use App\Lib\Deploy\Compose\ComposeRequiredEnv;
use App\Lib\Deploy\Compose\ComposeYaml;
use PHPUnit\Framework\TestCase;

/**
 * A required variable a compose file reads as a host path is a setting the project needs: a generated
 * secret there is a file name nothing has, and compose fails with "bind source path does not exist".
 */
class ComposeRequiredPathVariablesTest extends TestCase
{
    private const SEED = 'test-seed';

    /** AImanager's shape: the secret file's path is required and names a password. */
    private const SECRET_FILE = <<<'YAML'
services:
  web:
    image: ghcr.io/acme/web:1
    secrets:
      - web_access_password
    environment:
      WEB_SECRET: ${WEB_SECRET:?set WEB_SECRET}
secrets:
  web_access_password:
    file: ${CODEXMANAGER_WEB_ACCESS_PASSWORD_FILE_HOST:?Set CODEXMANAGER_WEB_ACCESS_PASSWORD_FILE_HOST to the password file}
YAML;

    private const BIND_AND_FILE_NAMES = <<<'YAML'
services:
  web:
    image: ghcr.io/acme/web:1
    volumes:
      - ${SECRET_KEYS_DIR:?set it}:/keys:ro
      - type: bind
        source: ${TOKEN_STORE:?set it}
        target: /tokens
    environment:
      DB_PASSWORD_FILE: ${DB_PASSWORD_FILE:?set it}
      API_TOKEN_PATH: ${API_TOKEN_PATH:?set it}
      SESSION_SECRET: ${SESSION_SECRET:?set it}
YAML;

    public function test_placeholders_leave_a_secrets_file_path_for_the_project_to_set(): void
    {
        $result = ComposePlaceholders::fill(self::parsed(self::SECRET_FILE), self::SEED);

        $this->assertSame(['WEB_SECRET'], $result['secrets']);
        $this->assertStringStartsWith('${CODEXMANAGER_WEB_ACCESS_PASSWORD_FILE_HOST:?', $result['compose']['secrets']['web_access_password']['file']);
        $this->assertStringNotContainsString('${', $result['compose']['services']['web']['environment']['WEB_SECRET']);
    }

    public function test_placeholders_leave_bind_sources_and_file_or_path_names_unset(): void
    {
        $result = ComposePlaceholders::fill(self::parsed(self::BIND_AND_FILE_NAMES), self::SEED);
        $web = $result['compose']['services']['web'];

        $this->assertSame(['SESSION_SECRET'], $result['secrets']);
        $this->assertStringStartsWith('${SECRET_KEYS_DIR:?', $web['volumes'][0]);
        $this->assertStringStartsWith('${TOKEN_STORE:?', $web['volumes'][1]['source']);
        $this->assertStringStartsWith('${DB_PASSWORD_FILE:?', $web['environment']['DB_PASSWORD_FILE']);
        $this->assertStringStartsWith('${API_TOKEN_PATH:?', $web['environment']['API_TOKEN_PATH']);
    }

    public function test_env_leaves_a_secrets_file_path_for_the_project_to_set(): void
    {
        $missing = ComposeRequiredEnv::missing([['dir' => '', 'yaml' => self::SECRET_FILE]], [], self::SEED);

        $this->assertSame(['WEB_SECRET'], array_keys($missing));
    }

    public function test_env_leaves_bind_sources_and_file_or_path_names_unset(): void
    {
        $missing = ComposeRequiredEnv::missing([['dir' => '', 'yaml' => self::BIND_AND_FILE_NAMES]], [], self::SEED);

        $this->assertSame(['SESSION_SECRET'], array_keys($missing));
    }

    /**
     * @return array<string, mixed>
     */
    private static function parsed(string $yaml): array
    {
        $parsed = ComposeYaml::parse($yaml);
        self::assertIsArray($parsed);

        return $parsed;
    }
}
