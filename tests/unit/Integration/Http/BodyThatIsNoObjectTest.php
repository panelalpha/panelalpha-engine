<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProblemException;
use App\Http\Requests\ApiTokenStoreRequest;
use App\Http\Requests\BackupStoreRequest;
use App\Http\Requests\DomainStoreRequest;
use App\Http\Requests\MysqlDatabaseStoreRequest;
use App\Http\Requests\UserStoreRequest;
use App\Models\PersonalAccessToken;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\Support\InMemoryDatabase;
use Tests\TestCase;

/**
 * A JSON body that is a scalar or a list has no fields: the bodies that refuse unknown fields reported its items as
 * fields `0`, `1`, ... with `errors` as a list of lists. It is a 400 `invalid_json`, as a body that does not parse is.
 */
class BodyThatIsNoObjectTest extends TestCase
{
    use InMemoryDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootInMemoryDatabase();
        $this->withoutMiddleware();
    }

    /** @return array<string, array{string}> */
    public static function bodiesThatAreNoObject(): array
    {
        return [
            'a list of strings' => ['["name", "routes"]'],
            'a list of objects' => ['[{"name": "ci"}]'],
            'a string' => ['"ci"'],
            'a number' => ['42'],
            'true' => ['true'],
        ];
    }

    #[DataProvider('bodiesThatAreNoObject')]
    public function test_a_body_that_is_no_object_is_refused_as_invalid_json(string $body): void
    {
        $this->call('POST', '/api/api-tokens', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body)
            ->assertStatus(400)
            ->assertJsonPath('problems.0.field', 'body')
            ->assertJsonPath('problems.0.code', 'invalid_json')
            ->assertJsonPath('errors.body.0', fn (string $message): bool => str_starts_with($message, 'The request body must be a JSON object'));

        $this->assertSame(0, PersonalAccessToken::query()->count(), 'nothing was minted');
    }

    /** @return array<string, array{class-string<FormRequest>}> */
    public static function requestsThatRefuseUnknownFields(): array
    {
        return [
            'domain create' => [DomainStoreRequest::class],
            'API token mint' => [ApiTokenStoreRequest::class],
            'MySQL database create' => [MysqlDatabaseStoreRequest::class],
            'backup create' => [BackupStoreRequest::class],
            'project create' => [UserStoreRequest::class],
        ];
    }

    /** @param class-string<FormRequest> $class */
    #[DataProvider('requestsThatRefuseUnknownFields')]
    public function test_every_body_that_refuses_unknown_fields_refuses_a_list(string $class): void
    {
        try {
            $this->prepare($class, '["0", "1"]');
            $this->fail('a list was read as a body of fields');
        } catch (ProblemException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame([['field' => 'body', 'code' => 'invalid_json']], array_map(
                static fn (array $problem): array => ['field' => $problem['field'], 'code' => $problem['code']],
                $e->problems
            ));
        }
    }

    /** @return array<string, array{string}> */
    public static function bodiesThatPass(): array
    {
        return ['an object' => ['{"name": "ci"}'], 'an empty object' => ['{}'], 'an empty list, as clients send for {}' => ['[]'], 'no body' => ['']];
    }

    #[DataProvider('bodiesThatPass')]
    public function test_an_object_or_an_empty_body_passes_the_shape_check(string $body): void
    {
        $request = ApiTokenStoreRequest::createFrom(self::jsonRequest($body));

        (new ReflectionMethod($request, 'refuseBodyThatIsNoObject'))->invoke($request);

        $this->addToAssertionCount(1);
    }

    /** @param class-string<FormRequest> $class */
    private function prepare(string $class, string $body): FormRequest
    {
        $request = $class::createFrom(self::jsonRequest($body));
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make('redirect'));
        (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

        return $request;
    }

    private static function jsonRequest(string $body): Request
    {
        return Request::create('/api/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], $body);
    }
}
