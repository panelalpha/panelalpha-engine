<?php

namespace Tests\Integration\Http;

use App\Http\Middleware\Authenticate;
use App\Http\Requests\Wp\WpPluginInstallRequest;
use App\Http\Requests\Wp\WpThemeInstallRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * POST /wp/plugins/install and /wp/themes/install take exactly one of slug, url
 * and file, then force, path, service and skip_plugins. A field they do not take
 * is a 422 that names it; it used to be dropped without a word, and the install
 * came from wordpress.org instead.
 */
class WpInstallUnknownFieldHttpTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware(Authenticate::class);
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return [
            'plugins' => ['plugins'],
            'themes' => ['themes'],
        ];
    }

    /** @return array<string, array{string, class-string<FormRequest>}> */
    public static function installs(): array
    {
        return [
            'plugins' => ['plugins', WpPluginInstallRequest::class],
            'themes' => ['themes', WpThemeInstallRequest::class],
        ];
    }

    /** @return list<array{string, string}> */
    private function problems(TestResponse $response): array
    {
        return array_map(
            static fn (array $problem): array => [$problem['field'], $problem['code']],
            $response->json('problems') ?? [],
        );
    }

    #[DataProvider('kinds')]
    public function test_a_field_the_body_does_not_take_is_a_422_that_names_it(string $kind): void
    {
        $response = $this->postJson("/api/projects/fe118/wp/{$kind}/install", [
            'slug' => 'hello-dolly',
            'zip' => 'https://downloads.wordpress.org/plugin/hello-dolly.1.7.3.zip',
        ]);

        $response->assertStatus(422);
        $this->assertSame([['zip', 'unknown_field']], $this->problems($response));
        $this->assertSame(['`zip` is not a field of this body.'], $response->json('errors.zip'));
    }

    #[DataProvider('kinds')]
    public function test_each_field_the_body_does_not_take_is_named(string $kind): void
    {
        $response = $this->postJson("/api/projects/fe118/wp/{$kind}/install", [
            'slug' => 'hello-dolly',
            'activate' => true,
            'version' => '1.7.2',
        ]);

        $response->assertStatus(422);
        $this->assertSame([['activate', 'unknown_field'], ['version', 'unknown_field']], $this->problems($response));
    }

    #[DataProvider('kinds')]
    public function test_the_refusal_comes_before_the_project_is_read(string $kind): void
    {
        $missing = $this->postJson("/api/projects/fe118-missing/wp/{$kind}/install", ['slug' => 'hello-dolly']);
        $missing->assertStatus(404);

        $refused = $this->postJson("/api/projects/fe118-missing/wp/{$kind}/install", [
            'slug' => 'hello-dolly',
            'version' => '1.7.2',
        ]);

        $this->assertSame([['version', 'unknown_field']], $this->problems($refused));
        $this->assertSame(422, $refused->getStatusCode());
    }

    /**
     * @param  class-string<FormRequest>  $request
     */
    #[DataProvider('installs')]
    public function test_every_field_of_the_body_still_validates(string $kind, string $request): void
    {
        $form = $request::create("/api/projects/fe118/wp/{$kind}/install", 'POST', [
            'slug' => 'hello-dolly',
            'force' => true,
            'path' => 'blog',
            'service' => 'wordpress',
            'skip_plugins' => true,
        ]);
        $form->setContainer($this->app);
        $form->validateResolved();

        $this->assertSame([
            'slug' => 'hello-dolly',
            'force' => true,
            'path' => 'blog',
            'service' => 'wordpress',
            'skip_plugins' => true,
        ], $form->validated());
    }

    /** @return array<string, array{string, class-string<FormRequest>, array<string, mixed>}> */
    public static function packageBodies(): array
    {
        $bodies = [
            'a url' => ['url' => 'https://panel.example.test/packages/my.zip', 'force' => true],
            'a file' => ['file' => 'uploads/my.zip', 'force' => true],
        ];
        $cases = [];
        foreach (self::installs() as $kind => [$path, $request]) {
            foreach ($bodies as $name => $body) {
                $cases["{$kind}, {$name}"] = [$path, $request, $body];
            }
        }

        return $cases;
    }

    /**
     * @param  class-string<FormRequest>  $request
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('packageBodies')]
    public function test_a_url_or_a_file_takes_the_place_of_the_slug(string $kind, string $request, array $body): void
    {
        $form = $request::create("/api/projects/fe118/wp/{$kind}/install", 'POST', $body);
        $form->setContainer($this->app);
        $form->validateResolved();

        $this->assertSame($body, $form->validated());
    }

    /** @return array<string, array{string, array<string, mixed>, string}> */
    public static function notExactlyOneSource(): array
    {
        $cases = [];
        foreach (self::kinds() as $kind => [$path]) {
            $cases["{$kind}: none"] = [$path, ['force' => true], 'slug'];
            $cases["{$kind}: slug and url"] = [$path, ['slug' => 'hello-dolly', 'url' => 'https://example.test/x.zip'], 'slug'];
            $cases["{$kind}: slug and file"] = [$path, ['slug' => 'hello-dolly', 'file' => 'x.zip'], 'slug'];
            $cases["{$kind}: url and file"] = [$path, ['url' => 'https://example.test/x.zip', 'file' => 'x.zip'], 'url'];
            $cases["{$kind}: a plain http url"] = [$path, ['url' => 'http://example.test/x.zip'], 'url'];
            $cases["{$kind}: a url that is no url"] = [$path, ['url' => '--require=/etc/passwd'], 'url'];
        }

        return $cases;
    }

    /** @param  array<string, mixed>  $body */
    #[DataProvider('notExactlyOneSource')]
    public function test_a_body_without_exactly_one_https_source_is_a_422_on_it(string $kind, array $body, string $field): void
    {
        $response = $this->postJson("/api/projects/fe118/wp/{$kind}/install", $body);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([$field]);
    }

    #[DataProvider('kinds')]
    public function test_a_file_wp_cli_would_read_as_an_option_is_refused(string $kind): void
    {
        $response = $this->postJson("/api/projects/fe118/wp/{$kind}/install", ['file' => '--exec=phpinfo();']);

        $response->assertStatus(422);
        $this->assertSame([['file', 'file_option_like']], $this->problems($response));
    }
}
