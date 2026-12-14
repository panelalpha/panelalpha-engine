<?php

namespace Tests\Integration;

use App\Exceptions\NotFoundException;
use App\Http\Controllers\User\AppUserController;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

/**
 * appManager() aborts with its own status/message (e.g. 403 "only available
 * on container projects") via abort(Response), which throws an
 * HttpResponseException whose getMessage() is empty. Every app/* endpoint
 * passes it through rather than flatten it into an empty-message 422.
 */
class AppUserExceptionHandlingTest extends TestCase
{
    private function rethrow(\Exception $e): void
    {
        $controller = new AppUserController();
        (new ReflectionMethod($controller, 'rethrowAppException'))->invoke($controller, $e);
    }

    public function test_an_http_response_exception_passes_through_unchanged(): void
    {
        $response = new JsonResponse(['message' => 'App user management works only on container projects (template dind).'], 403);
        $original = new HttpResponseException($response);

        try {
            $this->rethrow($original);
            $this->fail('Expected HttpResponseException');
        } catch (HttpResponseException $caught) {
            $this->assertSame($original, $caught);
            $this->assertSame(403, $caught->getResponse()->getStatusCode());
        }
    }

    public function test_a_not_found_passes_through_with_its_own_message(): void
    {
        $original = new NotFoundException("App user '999' not found.");

        try {
            $this->rethrow($original);
            $this->fail('Expected NotFoundException');
        } catch (NotFoundException $caught) {
            $this->assertSame($original, $caught);
            $this->assertSame("App user '999' not found.", $caught->getMessage());
        }
    }

    public function test_a_genuine_app_failure_becomes_a_validation_error_with_its_message(): void
    {
        try {
            $this->rethrow(new \Exception('App management is not supported for this application'));
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertSame(
                ['App management is not supported for this application'],
                $e->errors()['app'] ?? null
            );
        }
    }
}
