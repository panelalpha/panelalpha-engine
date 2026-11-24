<?php

namespace Tests\Integration\Http;

use App\Exceptions\ProblemException;
use App\Http\Requests\UserCloneRequest;
use App\Http\Requests\UserUpdateRequest;
use Illuminate\Foundation\Http\FormRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The clone and update bodies refuse a key they do not have, as the create body does. */
class ProjectBodyUnknownFieldTest extends TestCase
{
    /**
     * @param  class-string<FormRequest>  $class
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('unknownFieldProvider')]
    public function test_an_unknown_key_is_refused_naming_it(string $class, array $body, string $field): void
    {
        try {
            $this->prepare($class, $body);
            $this->fail('The body was accepted.');
        } catch (ProblemException $e) {
            $this->assertSame([['field' => $field, 'code' => 'unknown_field', 'message' => "`{$field}` is not a field of this body."]], $e->problems);
        }
    }

    /** @return array<string, array{class-string<FormRequest>, array<string, mixed>, string}> */
    public static function unknownFieldProvider(): array
    {
        return [
            'clone with the MCP argument name' => [UserCloneRequest::class, ['new_name' => 'shopcopy'], 'new_name'],
            'update with a typo' => [UserUpdateRequest::class, ['memory_limt' => 256], 'memory_limt'],
            'update with the create body shape' => [UserUpdateRequest::class, ['limits' => ['memory' => 1024]], 'limits'],
        ];
    }

    /**
     * @param  class-string<FormRequest>  $class
     * @param  array<string, mixed>  $body
     */
    #[DataProvider('knownFieldProvider')]
    public function test_known_keys_pass(string $class, array $body): void
    {
        $this->prepare($class, $body);

        $this->addToAssertionCount(1);
    }

    /** @return array<string, array{class-string<FormRequest>, array<string, mixed>}> */
    public static function knownFieldProvider(): array
    {
        return [
            'clone' => [UserCloneRequest::class, ['new_username' => 'shopcopy', 'domain' => 'copy.example.com', 'copy_databases' => false]],
            'update' => [UserUpdateRequest::class, ['memory_limit' => 2048, 'email' => 'ops@example.com']],
        ];
    }

    /**
     * @param  class-string<FormRequest>  $class
     * @param  array<string, mixed>  $body
     */
    private function prepare(string $class, array $body): void
    {
        $request = $class::create('/api/projects/shop', 'PUT', $body);
        $request->setContainer($this->app);

        $prepare = new \ReflectionMethod($request, 'prepareForValidation');
        $prepare->invoke($request);
    }
}
