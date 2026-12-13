<?php

namespace Tests\Integration\Http;

use App\Exceptions\Handler;
use App\Http\Middleware\Authenticate;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InMemoryDatabase;
use Tests\Support\ScriptedBroker;
use Tests\TestCase;

/**
 * A NUL byte reached escapeshellarg() from `ssh/command` and the caller got a 500 for its own input: the field is refused
 * by name, and a NUL that reaches a C-string function through a field no rule covers is a 422, never a 500.
 */
class NulByteRefusalHttpTest extends TestCase
{
    use InMemoryDatabase;

    private ScriptedBroker $broker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->withoutMiddleware(Authenticate::class);
        $this->broker = new ScriptedBroker();
        $this->makeUser('shop', ['template' => 'dind']);
    }

    protected function tearDown(): void
    {
        $this->broker->uninstall();
        parent::tearDown();
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function commandsWithANul(): array
    {
        return [
            'in the command' => [['command' => "echo a\0b"], 'command'],
            'in the working directory' => [['command' => 'id', 'cwd' => "/tmp\0x"], 'cwd'],
        ];
    }

    #[DataProvider('commandsWithANul')]
    public function test_a_command_with_a_nul_is_refused_by_name_and_nothing_runs(array $body, string $field): void
    {
        $response = $this->postJson('/api/projects/shop/ssh/command', $body);

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(["The {$field} field cannot contain a NUL byte."], $response->json("errors.{$field}"));
        $this->assertSame([], $this->broker->requests());
    }

    public function test_a_nul_that_reaches_a_c_string_function_is_a_422_not_a_500(): void
    {
        $request = Request::create('/api/projects/shop/password', 'PUT');
        $request->headers->set('Accept', 'application/json');

        $response = app(ExceptionHandler::class)->render(
            $request,
            new \ValueError('escapeshellarg(): Argument #1 ($arg) must not contain any null bytes'),
        );

        $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $this->assertSame(Handler::NUL_BYTE, json_decode((string) $response->getContent(), true)['code'] ?? null);
    }

    public function test_another_value_error_stays_a_server_error(): void
    {
        $request = Request::create('/api/projects/shop/password', 'PUT');
        $request->headers->set('Accept', 'application/json');

        $response = app(ExceptionHandler::class)->render($request, new \ValueError('array_combine(): Argument #1 must have the same number of elements'));

        $this->assertSame(500, $response->getStatusCode());
    }
}
