<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A value past the cap of a WP-CLI argument is a field error before the project is even read; one within it passes on
 * to the project lookup.
 */
class WpCliInputLengthHttpTest extends TestCase
{
    use InMemoryDatabase;

    private const PROJECT = '/api/projects/wp1520-missing';

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    public function test_an_option_value_past_the_cap_is_a_422_on_value(): void
    {
        foreach ([str_repeat('N', 1000000), str_repeat('N', 65535), str_repeat('"', 40000)] as $value) {
            $this->putJson(self::PROJECT.'/wp/options/blogname', ['value' => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['value'])
                ->assertJsonPath('errors.value.0', 'The value is too long: at most 65536 bytes.');
        }
    }

    public function test_an_option_value_within_the_cap_passes_to_the_project_lookup(): void
    {
        foreach (['Shop', str_repeat('N', 65534)] as $value) {
            $this->putJson(self::PROJECT.'/wp/options/blogname', ['value' => $value])->assertStatus(404);
        }
    }

    public function test_a_search_or_replacement_past_the_cap_is_a_422_on_its_field(): void
    {
        $long = str_repeat('x', 200000);
        $this->postJson(self::PROJECT.'/wp/search-replace', ['search' => $long, 'replacement' => 'y'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['search']);
        $this->postJson(self::PROJECT.'/wp/search-replace', ['search' => 'x', 'replacement' => str_repeat('y', 32769)])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['replacement']);
    }

    public function test_a_search_within_the_cap_passes_to_the_project_lookup(): void
    {
        $this->postJson(self::PROJECT.'/wp/search-replace', ['search' => str_repeat('x', 32768), 'replacement' => 'y'])
            ->assertStatus(404);
    }
}
