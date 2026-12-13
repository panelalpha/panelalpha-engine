<?php

namespace Tests\Integration;

use App\Exceptions\ProblemException;
use App\Http\Requests\DomainStoreRequest;
use Illuminate\Http\Request;
use ReflectionMethod;
use Tests\TestCase;

/**
 * `POST /projects/{p}/domains` refuses a key it does not take (`document_root`, say) by name, as the cron-job routes
 * do, rather than drop it and create a domain pointing somewhere else.
 */
class DomainStoreUnknownFieldTest extends TestCase
{
    /** @param array<string, mixed> $payload */
    private function prepare(array $payload): DomainStoreRequest
    {
        $request = DomainStoreRequest::createFrom(Request::create('/domains', 'POST', $payload));
        $request->setContainer($this->app);
        $request->setRedirector($this->app->make('redirect'));
        (new ReflectionMethod($request, 'prepareForValidation'))->invoke($request);

        return $request;
    }

    public function test_a_document_root_on_create_is_refused_by_name(): void
    {
        try {
            $this->prepare(['domain' => 'extra.example.com', 'type' => 'addon', 'document_root' => '/etc/cron.d']);
            $this->fail('document_root was accepted on create');
        } catch (ProblemException $e) {
            $this->assertSame('document_root', $e->problems[0]['field']);
            $this->assertSame('unknown_field', $e->problems[0]['code']);
        }
    }

    public function test_every_documented_field_is_still_taken(): void
    {
        $request = $this->prepare([
            'domain' => 'Sub.Example.com',
            'type' => 'subdomain',
            'parent_domain' => 'example.com',
            'no_ssl' => true,
            'aliases' => ['www.sub.example.com'],
        ]);

        $this->assertSame('sub', $request->input('type'));
        $this->assertSame('sub.example.com', $request->input('domain'));
    }
}
