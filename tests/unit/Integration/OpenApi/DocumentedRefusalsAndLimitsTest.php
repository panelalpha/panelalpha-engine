<?php

namespace Tests\Integration\OpenApi;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionNamedType;
use Tests\TestCase;
use Throwable;

/**
 * A client generated from the document has a branch only for the answers the document lists, and checks a value only
 * against the bounds it states. Every answer the engine gives a valid call, and every limit it enforces, is in it.
 */
class DocumentedRefusalsAndLimitsTest extends TestCase
{
    private const VERBS = ['get', 'put', 'post', 'patch', 'delete'];

    /** @var array<string, mixed>|null */
    private static ?array $spec = null;

    /** @return array<string, mixed> */
    private function spec(): array
    {
        if (self::$spec === null) {
            $dir = 'storage/framework/testing/openapi-'.bin2hex(random_bytes(4));
            File::makeDirectory(base_path($dir), 0755, true);

            try {
                config(['l5-swagger.defaults.paths.docs' => base_path($dir)]);
                $this->assertSame(0, Artisan::call('l5-swagger:generate'));
                self::$spec = json_decode(File::get(base_path($dir.'/api-docs.json')), true);
            } finally {
                File::deleteDirectory(base_path($dir));
            }
        }

        return self::$spec;
    }

    /** @return iterable<string, array<string, mixed>> */
    private function operations(): iterable
    {
        foreach ($this->spec()['paths'] as $path => $item) {
            foreach (self::VERBS as $verb) {
                if (isset($item[$verb])) {
                    yield strtoupper($verb).' '.$path => $item[$verb];
                }
            }
        }
    }

    public function test_every_operation_that_takes_the_token_documents_the_401_it_answers_without_one(): void
    {
        $missing = [];

        foreach ($this->operations() as $key => $operation) {
            $secured = array_filter($operation['security'] ?? [], fn (array $requirement): bool => array_key_exists('bearerAuth', $requirement));

            if ($secured !== [] && ! isset($operation['responses']['401'])) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_every_operation_that_reads_a_body_documents_the_400_for_json_that_does_not_parse(): void
    {
        $missing = [];

        foreach ($this->operations() as $key => $operation) {
            if (isset($operation['requestBody']) && ! str_contains((string) ($operation['responses']['400']['description'] ?? ''), 'invalid_json')) {
                $missing[] = $key;
            }
        }

        $this->assertSame([], $missing);
    }

    public function test_every_length_a_form_request_enforces_is_documented(): void
    {
        $undocumented = [];

        foreach (Router::getRoutes()->getRoutes() as $route) {
            $request = $this->formRequestOf($route);
            $path = '/'.preg_replace('#^api/#', '', $route->uri());

            if ($request === null || ! str_starts_with($route->uri(), 'api/')) {
                continue;
            }

            foreach (array_intersect(self::VERBS, array_map('strtolower', $route->methods())) as $verb) {
                $operation = $this->spec()['paths'][$path][$verb] ?? null;

                if ($operation === null) {
                    continue;
                }

                foreach ($this->stringLengths($request) as $field => $max) {
                    $documented = $this->documentedField($operation, $field);

                    if ($documented !== null && ($documented['type'] ?? null) === 'string' && ($documented['maxLength'] ?? null) !== $max) {
                        $undocumented[] = strtoupper($verb).' '.$path.' '.$field.' (at most '.$max.')';
                    }
                }
            }
        }

        $this->assertSame([], $undocumented);
    }

    /** @return array<string, array{string, string, string, string, int}> */
    public static function limitsValidatedInTheController(): array
    {
        return [
            'bug report title' => ['/bug-reports', 'post', 'title', 'maxLength', 200],
            'bug report description' => ['/bug-reports', 'post', 'description', 'maxLength', 8000],
            'bug report contact' => ['/bug-reports', 'post', 'contact', 'maxLength', 190],
            'bug report project' => ['/bug-reports', 'post', 'project', 'maxLength', 64],
            'trusted address' => ['/firewall/trusted', 'post', 'address', 'maxLength', 64],
            'project list page' => ['/projects', 'get', 'per_page', 'maximum', 200],
            'health probe attempts' => ['/projects/{username}/app/health', 'get', 'attempts', 'maximum', 10],
            'api token name' => ['/api-tokens', 'post', 'name', 'maxLength', 255],
            'prewarm budget' => ['/system/prewarm', 'put', 'budget', 'maxLength', 32],
            'domain document root' => ['/projects/{username}/domains/{domain}', 'put', 'document_root', 'maxLength', 4096],
        ];
    }

    #[DataProvider('limitsValidatedInTheController')]
    public function test_a_limit_the_engine_enforces_is_in_the_document(string $path, string $verb, string $field, string $bound, int $max): void
    {
        $operation = $this->spec()['paths'][$path][$verb] ?? null;
        $this->assertIsArray($operation, strtoupper($verb).' '.$path.' is not documented');

        $this->assertSame($max, $this->documentedField($operation, $field)[$bound] ?? null);
    }

    public function test_the_app_reads_document_what_a_project_without_app_management_answers(): void
    {
        foreach (['info', 'users', 'roles'] as $read) {
            $responses = $this->spec()['paths']['/projects/{username}/app/'.$read]['get']['responses'];

            $this->assertArrayHasKey('403', $responses, 'app/'.$read);
            $this->assertArrayHasKey('404', $responses, 'app/'.$read);
            $this->assertArrayHasKey('422', $responses, 'app/'.$read);
        }
    }

    public function test_a_health_check_that_passed_has_no_title_and_the_document_allows_it(): void
    {
        $data = $this->spec()['paths']['/projects/{username}/app/health']['get']['responses']['200']['content']['application/json']['schema']['properties']['data'];
        $check = $data['properties']['checks']['items']['properties'];

        foreach (['title', 'detail', 'fix'] as $field) {
            $this->assertTrue($check[$field]['nullable'] ?? false, $field.' is null on a passed check');
        }
    }

    /** @return class-string<FormRequest>|null */
    private function formRequestOf(Route $route): ?string
    {
        $action = $route->getActionName();

        if (! str_contains($action, '@')) {
            return null;
        }

        [$class, $method] = explode('@', $action, 2);

        if (! method_exists($class, $method)) {
            return null;
        }

        foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), FormRequest::class)) {
                return $type->getName();
            }
        }

        return null;
    }

    /**
     * The top-level fields the request checks as strings with a `max:`.
     *
     * @param  class-string<FormRequest>  $request
     * @return array<string, int>
     */
    private function stringLengths(string $request): array
    {
        try {
            $rules = (new $request)->rules();
        } catch (Throwable) {
            return [];
        }

        $lengths = [];

        foreach ((array) $rules as $field => $rule) {
            $tokens = array_filter(is_string($rule) ? explode('|', $rule) : (array) $rule, 'is_string');

            if (! is_string($field) || str_contains($field, '.') || ! in_array('string', $tokens, true)) {
                continue;
            }

            foreach ($tokens as $token) {
                if (preg_match('/^max:(\d+)$/', $token, $max) === 1) {
                    $lengths[$field] = (int) $max[1];
                }
            }
        }

        return $lengths;
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>|null
     */
    private function documentedField(array $operation, string $field): ?array
    {
        foreach ($operation['requestBody']['content'] ?? [] as $media) {
            if (isset($media['schema']['properties'][$field])) {
                return $media['schema']['properties'][$field];
            }
        }

        foreach ($operation['parameters'] ?? [] as $parameter) {
            if (($parameter['name'] ?? null) === $field && ($parameter['in'] ?? null) === 'query') {
                return $parameter['schema'] ?? null;
            }
        }

        return null;
    }
}
