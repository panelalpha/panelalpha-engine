<?php

namespace Tests\Integration\Http;

use App\Lib\Project\NewProjectRules;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A create takes the php-fpm pool and lsphp lines under the rules an update does: they are rendered into the
 * account's config as written, and a `listen` of the caller's would take the pool off the engine's socket.
 */
class CreateRuntimeSettingsLinesTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
    }

    /** @return array<string, array{string, string}> */
    public static function refusedLines(): array
    {
        return [
            'fpm line without a setting' => ['php_fpm_pool_settings', 'garbage'],
            'fpm listen' => ['php_fpm_pool_settings', 'listen = /tmp/x.sock'],
            'fpm user after a good line' => ['php_fpm_pool_settings', "pm.max_children = 8\nuser = root"],
            'fpm control character' => ['php_fpm_pool_settings', "pm.max_children = 8\x07"],
            'lsphp line without a setting' => ['lsphp_settings', 'garbage'],
            'lsphp markup' => ['lsphp_settings', 'PHP_LSAPI_CHILDREN=<35>'],
        ];
    }

    #[DataProvider('refusedLines')]
    public function test_a_create_refuses_a_line_an_update_refuses(string $field, string $value): void
    {
        $errors = Validator::make([$field => $value], [$field => $this->createRules($field)])->errors();

        $this->assertStringStartsWith('Line ', (string) $errors->first($field), "{$field}: {$value}");
    }

    public function test_a_create_takes_the_settings_an_update_takes(): void
    {
        $fpm = "pm = dynamic\npm.max_children = 8\n; a comment\nphp_admin_value[memory_limit] = 256M";

        $this->assertFalse(Validator::make(['php_fpm_pool_settings' => $fpm], ['php_fpm_pool_settings' => $this->createRules('php_fpm_pool_settings')])->fails());
        $this->assertFalse(Validator::make(['lsphp_settings' => "PHP_LSAPI_CHILDREN=12\nPHP_LSAPI_MAX_REQUESTS=200"], ['lsphp_settings' => $this->createRules('lsphp_settings')])->fails());
    }

    /** @return array<mixed> */
    private function createRules(string $field): array
    {
        return NewProjectRules::rules('username', null, false)[$field];
    }
}
